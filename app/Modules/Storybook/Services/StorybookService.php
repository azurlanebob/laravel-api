<?php

declare(strict_types=1);

namespace App\Modules\Storybook\Services;

use App\Modules\ChatHotPath\Models\ActorAvatar;
use App\Modules\ChatHotPath\Models\ChatMessage;
use App\Modules\ChatHotPath\Models\ChatMessageTranslation;
use App\Modules\ChatHotPath\Support\SupportedLocales;
use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\PlayerIdentity\Support\UserContext;
use App\Modules\Storybook\Models\Chapter;
use App\Modules\Storybook\Models\StorybookBookmark;
use App\Modules\Storybook\Models\StorybookReadingState;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class StorybookService
{
    /**
     * Localized labels for the virtual unchaptered section ("往昔手記").
     *
     * @var array<string, string>
     */
    private const array PAST_NOTES_LABELS = [
        'en' => 'Past Chronicles',
        'zh-TW' => '往昔手記',
        'zh-CN' => '往昔手记',
        'ja' => '往時の手記',
        'ko' => '지난 수기',
        'es' => 'Crónicas Pasadas',
        'pt-BR' => 'Crônicas Passadas',
        'fr' => 'Chroniques Passées',
        'de' => 'Frühere Aufzeichnungen',
        'ru' => 'Былые записки',
        'id' => 'Catatan Masa Lalu',
    ];

    /**
     * Localized fallback labels when a chapter's AI title is still awaiting completion.
     *
     * @var array<string, string>
     */
    private const array UNTITLED_CHAPTER_PREFIX = [
        'en' => 'Chronicle',
        'zh-TW' => '旅途篇章',
        'zh-CN' => '旅途篇章',
        'ja' => '旅の章',
        'ko' => '여정의 장',
        'es' => 'Crónica',
        'pt-BR' => 'Crônica',
        'fr' => 'Chronique',
        'de' => 'Kapitel',
        'ru' => 'Глава',
        'id' => 'Bab Perjalanan',
    ];

    /**
     * Public observer-dimension directory of all characters & NPCs in a world.
     *
     * @return list<array<string, mixed>>
     */
    public function listStorybooks(
        string $worldId,
        ?string $entityType,
        string $locale,
        ?string $search,
        ?UserContext $viewer,
    ): array {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        $viewerLocale = SupportedLocales::normalize($locale);
        $needle = mb_strtolower(trim((string) $search));
        $filterType = in_array($entityType, ['character', 'npc'], true) ? $entityType : 'all';

        $stats = $this->loadParticipantStats($cleanWorldId);
        $chapterCounts = $this->loadCharacterChapterCounts($cleanWorldId);

        $items = [];

        if ($filterType === 'all' || $filterType === 'character') {
            $characters = PlayerCharacter::query()
                ->where('world_id', $cleanWorldId)
                ->orderByDesc('updated_at')
                ->orderBy('id')
                ->get();

            $charIds = $characters->pluck('id')->all();
            $avatarsByChar = $this->loadAvatarsGrouped(ActorAvatar::ACTOR_TYPE_CHARACTER, $charIds);

            foreach ($characters as $char) {
                $stat = $stats['character'][$char->id] ?? ['entry_count' => 0, 'latest_star_timestamp' => (int) ($char->current_star_timestamp ?? 0)];
                $latestTs = (int) $stat['latest_star_timestamp'];
                $profile = $this->sanitizeCharacterProfile(
                    $char,
                    $avatarsByChar[(string) $char->id] ?? [],
                    $latestTs > 0 ? $latestTs : null,
                    $viewerLocale,
                    $viewer,
                );
                if ($needle !== '' && ! str_contains(mb_strtolower((string) $profile['name']), $needle)) {
                    continue;
                }
                $items[] = array_merge($profile, [
                    'chapter_count' => (int) ($chapterCounts[$char->id] ?? 0),
                    'entry_count' => (int) $stat['entry_count'],
                    'latest_star_timestamp' => $latestTs,
                ]);
            }
        }

        if (($filterType === 'all' || $filterType === 'npc') && Schema::hasTable('npcs')) {
            $npcs = DB::table('npcs')
                ->where('world_id', $cleanWorldId)
                ->orderBy('is_dynamic')
                ->orderBy('id')
                ->get();

            $npcIds = $npcs->pluck('id')->all();
            $avatarsByNpc = $this->loadAvatarsGrouped(ActorAvatar::ACTOR_TYPE_NPC, $npcIds);
            $identityByNpc = $this->loadNpcTimelineStates($cleanWorldId, WorldEntityState::ENTITY_NPC_IDENTITY, $npcIds);
            $appearanceByNpc = $this->loadNpcTimelineStates($cleanWorldId, WorldEntityState::ENTITY_NPC_APPEARANCE, $npcIds);
            $npcChapterCounts = $this->loadNpcChapterCounts($cleanWorldId);

            foreach ($npcs as $npc) {
                $stat = $stats['npc'][$npc->id] ?? ['entry_count' => 0, 'latest_star_timestamp' => 0];
                $latestTs = (int) $stat['latest_star_timestamp'];
                $profile = $this->sanitizeNpcProfile(
                    $npc,
                    $avatarsByNpc[(string) $npc->id] ?? [],
                    $latestTs > 0 ? $latestTs : null,
                    $viewerLocale,
                    $identityByNpc[(string) $npc->id] ?? [],
                    $appearanceByNpc[(string) $npc->id] ?? [],
                );
                if ($needle !== '' && ! $this->matchesNpcSearchNeedle($profile, $needle)) {
                    continue;
                }
                $items[] = array_merge($profile, [
                    'chapter_count' => (int) ($npcChapterCounts[(string) $npc->id] ?? 0),
                    'entry_count' => (int) $stat['entry_count'],
                    'latest_star_timestamp' => $latestTs,
                ]);
            }
        }

        if ($viewer !== null) {
            $items = $this->attachShelfStateAndSort($cleanWorldId, $viewer->sub, $items);
        }

        return $items;
    }

    /**
     * Load a single character or NPC storybook with chronological chapters & cursor-paginated entries.
     *
     * @return ?array<string, mixed>
     */
    public function getStorybook(
        string $entityType,
        string $entityId,
        string $worldId,
        string $locale,
        ?string $chapterId,
        ?int $afterStarTs,
        ?string $afterId,
        int $limit,
        ?UserContext $viewer,
    ): ?array {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        $viewerLocale = SupportedLocales::normalize($locale);
        $safeLimit = max(1, min(100, $limit));

        $profile = null;
        $milestones = [];

        if ($entityType === 'character') {
            $char = PlayerCharacter::query()
                ->where('world_id', $cleanWorldId)
                ->where('id', $entityId)
                ->first();
            if ($char === null) {
                return null;
            }
            $avatars = $this->loadAvatarsGrouped(ActorAvatar::ACTOR_TYPE_CHARACTER, [$entityId])[$entityId] ?? [];
            $profile = $this->sanitizeCharacterProfile($char, $avatars, null, $viewerLocale, $viewer);
        } elseif ($entityType === 'npc') {
            if (! Schema::hasTable('npcs')) {
                return null;
            }
            $npc = DB::table('npcs')
                ->where('world_id', $cleanWorldId)
                ->where('id', $entityId)
                ->first();
            if ($npc === null) {
                return null;
            }
            $avatars = $this->loadAvatarsGrouped(ActorAvatar::ACTOR_TYPE_NPC, [$entityId])[$entityId] ?? [];
            $identityStates = $this->loadNpcTimelineStates($cleanWorldId, WorldEntityState::ENTITY_NPC_IDENTITY, [$entityId])[$entityId] ?? [];
            $appearanceStates = $this->loadNpcTimelineStates($cleanWorldId, WorldEntityState::ENTITY_NPC_APPEARANCE, [$entityId])[$entityId] ?? [];
            $profile = $this->sanitizeNpcProfile($npc, $avatars, null, $viewerLocale, $identityStates, $appearanceStates);
            $milestones = $this->loadNpcMilestones($cleanWorldId, $entityId);
        } else {
            return null;
        }

        $chapters = $this->loadChaptersForEntity($cleanWorldId, $entityType, $entityId, $viewerLocale, $viewer, $profile['avatars'] ?? []);
        $entriesPage = $this->fetchChronologicalEntries(
            $cleanWorldId,
            $entityType,
            $entityId,
            $viewerLocale,
            $chapterId,
            $afterStarTs,
            $afterId,
            $safeLimit,
        );

        $readingState = null;
        $bookmarks = [];
        if ($viewer !== null) {
            $readingState = $this->loadSingleReadingState($viewer->sub, $cleanWorldId, $entityType, $entityId);
            $bookmarks = $this->loadEntityBookmarks($viewer->sub, $cleanWorldId, $entityType, $entityId);
        }

        return [
            'data' => [
                'profile' => $profile,
                'chapters' => $chapters,
                'entries' => $entriesPage['entries'],
                'milestones' => $milestones,
                'reading_state' => $readingState,
                'bookmarks' => $bookmarks,
            ],
            'meta' => [
                'world_id' => $cleanWorldId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'locale' => $viewerLocale,
                'chapter_id' => $chapterId,
                'has_more' => $entriesPage['has_more'],
                'next_cursor' => $entriesPage['next_cursor'],
            ],
        ];
    }

    /**
     * Rename a chapter belonging to the authenticated player's character.
     *
     * @return array{status: int, code?: string, message?: string, data?: array<string, mixed>}
     */
    public function renameChapter(
        string $chapterId,
        UserContext $user,
        ?string $title,
        bool $resetToDefault,
        string $locale = 'en',
    ): array {
        if (! Schema::hasTable('chapters')) {
            return ['status' => 404, 'code' => 'CHAPTER_NOT_FOUND', 'message' => 'Chapter not found.'];
        }

        $chapter = Chapter::query()->where('id', $chapterId)->first();
        if ($chapter === null) {
            return ['status' => 404, 'code' => 'CHAPTER_NOT_FOUND', 'message' => 'Chapter not found.'];
        }

        if ($chapter->character_id === null || trim((string) $chapter->character_id) === '') {
            return ['status' => 403, 'code' => 'FORBIDDEN', 'message' => 'Only chapters belonging to your character can be renamed.'];
        }

        $ownerSub = PlayerCharacter::query()
            ->where('id', $chapter->character_id)
            ->value('user_sub');

        if ($ownerSub === null || (string) $ownerSub !== $user->sub) {
            return ['status' => 403, 'code' => 'FORBIDDEN', 'message' => 'You do not have permission to rename another adventurer\'s chapter.'];
        }

        if ($resetToDefault) {
            $chapter->title_custom = null;
            $chapter->title_status = trim((string) ($chapter->title_canonical ?? '')) !== '' ? 'generated' : 'pending';
        } else {
            $cleanTitle = trim((string) $title);
            $chapter->title_custom = $cleanTitle;
            $chapter->title_status = 'custom';
        }
        $chapter->updated_at = now('UTC');
        $chapter->save();

        $viewerLocale = SupportedLocales::normalize($locale);

        return [
            'status' => 200,
            'data' => $this->formatChapter($chapter, $viewerLocale, true, 0, null),
        ];
    }

    /**
     * @param  list<ActorAvatar>  $avatars
     * @return array<string, mixed>
     */
    private function sanitizeCharacterProfile(
        PlayerCharacter $char,
        array $avatars,
        ?int $asOfStarTs,
        string $viewerLocale,
        ?UserContext $viewer,
    ): array {
        $vis = is_array($char->visibility_profile) ? $char->visibility_profile : [];
        $appearance = trim((string) ($vis['appearance_notes'] ?? ''));
        $translations = is_array($vis['appearance_translations'] ?? null) ? $vis['appearance_translations'] : [];
        if (isset($translations[$viewerLocale]) && trim((string) $translations[$viewerLocale]) !== '') {
            $appearance = trim((string) $translations[$viewerLocale]);
        } elseif ($viewerLocale === 'en' && trim((string) ($vis['appearance_notes_en'] ?? '')) !== '') {
            $appearance = trim((string) $vis['appearance_notes_en']);
        }
        if ($appearance === '') {
            $appearance = '一般長相';
        }

        $startTime = is_array($char->starting_star_time)
            ? StarCalendar::normalize($char->starting_star_time)
            : StarCalendar::defaultStartTime();
        $currentTime = is_array($char->current_star_time)
            ? StarCalendar::normalize($char->current_star_time)
            : $startTime;

        $timeline = $this->sanitizeAvatarTimeline($avatars, $asOfStarTs, $char->avatar_url ?? null);

        return [
            'entity_type' => 'character',
            'entity_id' => (string) $char->id,
            'world_id' => (string) ($char->world_id ?: World::DEFAULT_WORLD_ID),
            'name' => trim((string) $char->name) !== '' ? (string) $char->name : '無名旅人',
            'race' => (string) ($vis['race'] ?? '人類'),
            'gender' => (string) ($vis['gender'] ?? '未指定'),
            'body_type' => (string) ($vis['body_type'] ?? '一般體型'),
            'appearance_summary' => $appearance,
            'avatar_url' => $timeline['avatar_url'],
            'avatars' => $timeline['avatars'],
            'starting_star_time' => $startTime,
            'current_star_time' => $currentTime,
            'current_star_timestamp' => (int) ($char->current_star_timestamp ?: StarCalendar::toTimestamp($currentTime)),
            'is_owner' => $viewer !== null && (string) $char->user_sub === $viewer->sub,
        ];
    }

    /**
     * Strictly strip all internal NPC fields (rpg_class, persona_prompt, speaking_style, outward_demeanor,
     * inner_motivation, life_goal, short_term_goal, surface_persona, anomalies, personality_profile, visual_seed,
     * appearance_seed_prompt, age_at_spawn, birth_star_timestamp, natural_lifespan_years, expected_death_star_timestamp).
     *
     * @param  list<ActorAvatar>  $avatars
     * @param  list<WorldEntityState>  $identityStates
     * @param  list<WorldEntityState>  $appearanceStates
     * @return array<string, mixed>
     */
    private function sanitizeNpcProfile(
        object $npc,
        array $avatars,
        ?int $asOfStarTs,
        string $viewerLocale = 'en',
        array $identityStates = [],
        array $appearanceStates = [],
    ): array {
        $timeline = $this->sanitizeAvatarTimeline($avatars, $asOfStarTs, $npc->avatar_url ?? null);
        $cap = ($asOfStarTs !== null && $asOfStarTs > 0) ? $asOfStarTs : PHP_INT_MAX;

        $baseName = (string) $npc->name;
        $translations = $this->decodeTranslationsMap($npc->translations ?? null);
        $canonicalName = trim((string) ($npc->canonical_name ?? ''));
        $rawName = $baseName;
        $aliases = [];
        $addAlias = static function (string $val) use (&$aliases): void {
            $clean = trim($val);
            if ($clean !== '' && ! in_array($clean, $aliases, true)) {
                $aliases[] = $clean;
            }
        };
        $addAlias($baseName);
        $addAlias($canonicalName);
        foreach ($translations as $trVal) {
            $addAlias($trVal);
        }

        foreach ($identityStates as $st) {
            if ((int) ($st->effective_star_timestamp ?? 0) > $cap) {
                continue;
            }
            $payload = is_array($st->state_payload) ? $st->state_payload : [];
            $nextName = trim((string) ($payload['name'] ?? ''));
            $nextCanon = trim((string) ($payload['canonical_name'] ?? ''));
            $nextTrans = $this->decodeTranslationsMap($payload['translations'] ?? null);
            if ($nextName === '' && $nextCanon === '') {
                continue;
            }
            if ($nextName !== '') {
                $rawName = $nextName;
                $addAlias($nextName);
            }
            if ($nextCanon !== '') {
                $canonicalName = $nextCanon;
                $addAlias($nextCanon);
                if (! isset($nextTrans['en'])) {
                    $nextTrans['en'] = $nextCanon;
                }
            }
            if ($nextTrans !== []) {
                $translations = $nextTrans;
                foreach ($nextTrans as $trVal) {
                    $addAlias($trVal);
                }
            }
            if (is_array($payload['aliases'] ?? null)) {
                foreach ($payload['aliases'] as $al) {
                    if (is_string($al)) {
                        $addAlias($al);
                    }
                }
            }
        }

        $resolvedName = $this->resolveLocalizedNpcName(
            $rawName,
            $canonicalName,
            $translations,
            $viewerLocale,
        );

        $appearanceSummary = (string) ($npc->appearance_summary ?? '');
        $appearanceTranslations = [];
        $latestAppearance = null;
        foreach ($appearanceStates as $st) {
            if ((int) ($st->effective_star_timestamp ?? 0) <= $cap) {
                $latestAppearance = $st;
            }
        }
        if ($latestAppearance instanceof WorldEntityState) {
            $payload = is_array($latestAppearance->state_payload) ? $latestAppearance->state_payload : [];
            $appearanceTranslations = $this->decodeTranslationsMap($payload['translations'] ?? $latestAppearance->summary_translations ?? null);
            if (isset($payload['appearance_summary_en']) && is_string($payload['appearance_summary_en']) && trim($payload['appearance_summary_en']) !== '') {
                $appearanceTranslations['en'] = $appearanceTranslations['en'] ?? trim($payload['appearance_summary_en']);
            }
            if (isset($payload['appearance_summary']) && is_string($payload['appearance_summary']) && trim($payload['appearance_summary']) !== '') {
                $appearanceTranslations['zh-TW'] = $appearanceTranslations['zh-TW'] ?? trim($payload['appearance_summary']);
            }
            $normLocale = SupportedLocales::normalize($viewerLocale);
            if (isset($appearanceTranslations[$normLocale]) && trim($appearanceTranslations[$normLocale]) !== '') {
                $appearanceSummary = trim($appearanceTranslations[$normLocale]);
            } else {
                $resolvedApp = trim($latestAppearance->resolveSummaryForLocale($normLocale));
                if ($resolvedApp !== '') {
                    $appearanceSummary = $resolvedApp;
                }
            }
        }

        return [
            'entity_type' => 'npc',
            'entity_id' => (string) $npc->id,
            'world_id' => (string) ($npc->world_id ?: World::DEFAULT_WORLD_ID),
            'name' => $resolvedName,
            'canonical_name' => $canonicalName !== '' ? $canonicalName : null,
            'translations' => $translations !== [] ? $translations : null,
            'aliases' => count($aliases) > 1 ? $aliases : null,
            'race' => (string) ($npc->race ?? '人類'),
            'appearance_summary' => $appearanceSummary,
            'appearance_translations' => $appearanceTranslations !== [] ? $appearanceTranslations : null,
            'mobility' => (string) ($npc->mobility ?? 'anchored'),
            'home_location' => (string) ($npc->home_location ?? ''),
            'avatar_url' => $timeline['avatar_url'],
            'avatars' => $timeline['avatars'],
            'is_owner' => false,
        ];
    }

    /**
     * @param  list<ActorAvatar>  $avatars
     * @return array{avatar_url: ?string, avatars: list<array<string, mixed>>}
     */
    private function sanitizeAvatarTimeline(array $avatars, ?int $asOfStarTs, ?string $fallbackUrl): array
    {
        $sanitizedAvatars = [];
        $resolvedAvatarUrl = '';
        $cap = ($asOfStarTs !== null && $asOfStarTs > 0) ? $asOfStarTs : PHP_INT_MAX;

        foreach ($avatars as $av) {
            $sanitizedAvatars[] = [
                'id' => (string) $av->id,
                'actor_type' => (string) ($av->actor_type ?: ActorAvatar::ACTOR_TYPE_NPC),
                'actor_id' => (string) $av->actor_id,
                'effective_star_time' => is_array($av->effective_star_time) ? $av->effective_star_time : null,
                'effective_star_timestamp' => (int) $av->effective_star_timestamp,
                'image_url' => (string) $av->image_url,
                'appearance_delta' => $av->appearance_delta !== null ? (string) $av->appearance_delta : null,
                'trigger_reason' => (string) ($av->trigger_reason ?: 'initial_spawn'),
            ];
            if ((int) $av->effective_star_timestamp <= $cap && (string) $av->image_url !== '') {
                $resolvedAvatarUrl = (string) $av->image_url;
            }
        }
        if ($resolvedAvatarUrl === '' && $sanitizedAvatars !== []) {
            $resolvedAvatarUrl = (string) $sanitizedAvatars[0]['image_url'];
        }
        if ($resolvedAvatarUrl === '' && trim((string) ($fallbackUrl ?? '')) !== '') {
            $resolvedAvatarUrl = trim((string) $fallbackUrl);
        }

        return [
            'avatar_url' => $resolvedAvatarUrl !== '' ? $resolvedAvatarUrl : null,
            'avatars' => $sanitizedAvatars,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function decodeTranslationsMap(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $loc => $val) {
            if (! is_string($loc) || ! is_string($val)) {
                continue;
            }
            $trimmed = trim($val);
            if ($trimmed !== '') {
                $out[SupportedLocales::normalize($loc)] = $trimmed;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $translations
     */
    private function resolveLocalizedNpcName(string $fallbackName, string $canonicalName, array $translations, string $viewerLocale): string
    {
        $norm = SupportedLocales::normalize($viewerLocale);
        if (isset($translations[$norm]) && trim($translations[$norm]) !== '') {
            return trim($translations[$norm]);
        }
        if ($norm === 'en' && trim($canonicalName) !== '') {
            return trim($canonicalName);
        }
        $cleanFallback = trim($fallbackName);

        return $cleanFallback !== '' ? $cleanFallback : trim($canonicalName);
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function matchesNpcSearchNeedle(array $profile, string $needle): bool
    {
        if (str_contains(mb_strtolower((string) ($profile['name'] ?? '')), $needle)) {
            return true;
        }
        if (str_contains(mb_strtolower((string) ($profile['canonical_name'] ?? '')), $needle)) {
            return true;
        }
        $translations = is_array($profile['translations'] ?? null) ? $profile['translations'] : [];
        foreach ($translations as $label) {
            if (is_string($label) && str_contains(mb_strtolower($label), $needle)) {
                return true;
            }
        }
        $aliases = is_array($profile['aliases'] ?? null) ? $profile['aliases'] : [];
        foreach ($aliases as $alias) {
            if (is_string($alias) && str_contains(mb_strtolower($alias), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $npcIds
     * @return array<string, list<WorldEntityState>>
     */
    private function loadNpcTimelineStates(string $worldId, string $entityType, array $npcIds): array
    {
        if ($npcIds === [] || ! Schema::hasTable('world_entity_states')) {
            return [];
        }

        $rows = WorldEntityState::query()
            ->where('world_id', $worldId)
            ->where('entity_type', $entityType)
            ->whereIn('entity_id', $npcIds)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row->entity_id][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $npcIds
     * @return array<string, array{name: string, canonical_name: string, translations: array<string, string>}>
     */
    private function loadNpcBaseIdentityRecords(array $npcIds): array
    {
        if ($npcIds === [] || ! Schema::hasTable('npcs')) {
            return [];
        }
        $cols = ['id', 'name'];
        if (Schema::hasColumn('npcs', 'canonical_name')) {
            $cols[] = 'canonical_name';
        }
        if (Schema::hasColumn('npcs', 'translations')) {
            $cols[] = 'translations';
        }
        $out = [];
        foreach (DB::table('npcs')->whereIn('id', $npcIds)->get($cols) as $row) {
            $out[(string) $row->id] = [
                'name' => (string) $row->name,
                'canonical_name' => trim((string) ($row->canonical_name ?? '')),
                'translations' => $this->decodeTranslationsMap($row->translations ?? null),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, array{name: string, canonical_name: string, translations: array<string, string>}>  $baseRecords
     * @param  array<string, list<WorldEntityState>>  $identityTimelines
     */
    private function resolveNpcSenderNameAt(
        string $npcId,
        string $rawSenderName,
        int $starTs,
        string $messageId,
        array $baseRecords,
        array $identityTimelines,
        string $viewerLocale,
    ): string {
        $base = $baseRecords[$npcId] ?? null;
        $timeline = $identityTimelines[$npcId] ?? [];
        $cleanSender = trim($rawSenderName);

        if ($timeline !== [] && $starTs > 0) {
            $matchedState = null;
            foreach ($timeline as $st) {
                $effTs = (int) ($st->effective_star_timestamp ?? 0);
                if ($effTs > $starTs) {
                    break;
                }
                if ($effTs === $starTs) {
                    $payload = is_array($st->state_payload) ? $st->state_payload : [];
                    $newName = trim((string) ($payload['name'] ?? ''));
                    $newCanon = trim((string) ($payload['canonical_name'] ?? ''));
                    $newTrans = $this->decodeTranslationsMap($payload['translations'] ?? null);
                    $matchesNew = $cleanSender !== '' && (
                        strcasecmp($cleanSender, $newName) === 0
                        || ($newCanon !== '' && strcasecmp($cleanSender, $newCanon) === 0)
                        || in_array($cleanSender, array_values($newTrans), true)
                    );
                    $srcMsgId = trim((string) ($st->source_message_id ?? ''));
                    if (! $matchesNew && ($srcMsgId === '' || strcmp($messageId, $srcMsgId) <= 0)) {
                        continue;
                    }
                }
                $matchedState = $st;
            }

            if ($matchedState instanceof WorldEntityState) {
                $payload = is_array($matchedState->state_payload) ? $matchedState->state_payload : [];
                $stName = trim((string) ($payload['name'] ?? ''));
                $stCanon = trim((string) ($payload['canonical_name'] ?? ''));
                $stTrans = $this->decodeTranslationsMap($payload['translations'] ?? null);

                return $this->resolveLocalizedNpcName($stName !== '' ? $stName : $cleanSender, $stCanon, $stTrans, $viewerLocale);
            }
        }

        if ($base !== null) {
            return $this->resolveLocalizedNpcName($base['name'], $base['canonical_name'], $base['translations'], $viewerLocale);
        }

        return $cleanSender;
    }

    /**
     * @param  list<array<string, mixed>>  $npcAvatars
     * @return list<array<string, mixed>>
     */
    private function loadChaptersForEntity(
        string $worldId,
        string $entityType,
        string $entityId,
        string $viewerLocale,
        ?UserContext $viewer,
        array $npcAvatars,
    ): array {
        if (! Schema::hasTable('story_participants') || ! Schema::hasTable('chat_messages')) {
            return [];
        }

        $chapterRows = collect();
        $chapterStats = [];
        $pastNotesCount = 0;
        $pastMinTs = null;
        $pastMaxTs = 0;

        $rows = DB::table('story_participants as sp')
            ->join('chat_messages as cm', 'cm.id', '=', 'sp.message_id')
            ->where('sp.world_id', $worldId)
            ->where('sp.entity_type', $entityType)
            ->where('sp.entity_id', $entityId)
            ->select([
                'cm.chapter_id',
                DB::raw('COALESCE(sp.star_timestamp, cm.star_timestamp, 0) as star_ts'),
            ])
            ->get();

        foreach ($rows as $row) {
            $cid = $row->chapter_id !== null ? trim((string) $row->chapter_id) : '';
            $ts = (int) $row->star_ts;
            if ($cid === '') {
                $pastNotesCount++;
                $pastMinTs = $pastMinTs === null ? $ts : min($pastMinTs, $ts);
                $pastMaxTs = max($pastMaxTs, $ts);
            } else {
                if (! isset($chapterStats[$cid])) {
                    $chapterStats[$cid] = ['count' => 0, 'min_ts' => $ts, 'max_ts' => $ts];
                }
                $chapterStats[$cid]['count']++;
                $chapterStats[$cid]['min_ts'] = min($chapterStats[$cid]['min_ts'], $ts);
                $chapterStats[$cid]['max_ts'] = max($chapterStats[$cid]['max_ts'], $ts);
            }
        }

        if (Schema::hasTable('chapters')) {
            $chapterIds = array_keys($chapterStats);
            $query = Chapter::query()->where('world_id', $worldId);
            if ($entityType === 'character') {
                $query->where(function ($q) use ($entityId, $chapterIds): void {
                    $q->where('character_id', $entityId);
                    if ($chapterIds !== []) {
                        $q->orWhereIn('id', $chapterIds);
                    }
                });
            } else {
                if ($chapterIds !== []) {
                    $query->whereIn('id', $chapterIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }
            $chapterRows = $query
                ->orderBy('start_star_timestamp')
                ->orderBy('id')
                ->get();
        }

        $ownerSubMap = [];
        $charIds = $chapterRows->pluck('character_id')->filter()->unique()->values()->all();
        if ($viewer !== null && $charIds !== []) {
            $ownerSubMap = PlayerCharacter::query()
                ->whereIn('id', $charIds)
                ->pluck('user_sub', 'id')
                ->all();
        }

        $formatted = [];
        if ($pastNotesCount > 0) {
            $startTs = (int) ($pastMinTs ?? 0);
            $formatted[] = [
                'id' => 'past_notes',
                'world_id' => $worldId,
                'room_id' => null,
                'character_id' => $entityType === 'character' ? $entityId : null,
                'location_id' => null,
                'location_name' => null,
                'title' => self::PAST_NOTES_LABELS[$viewerLocale] ?? self::PAST_NOTES_LABELS['en'],
                'title_canonical' => self::PAST_NOTES_LABELS['en'],
                'title_custom' => null,
                'is_custom_title' => false,
                'is_virtual_past_notes' => true,
                'can_rename' => false,
                'start_star_timestamp' => $startTs,
                'end_star_timestamp' => $pastMaxTs,
                'start_star_time' => $startTs > 0 ? StarCalendar::fromTimestamp($startTs) : null,
                'end_star_time' => $pastMaxTs > 0 ? StarCalendar::fromTimestamp($pastMaxTs) : null,
                'avatar_url' => $this->resolveSanitizedAvatarAt($npcAvatars, $pastMaxTs),
                'entry_count' => $pastNotesCount,
            ];
        }

        foreach ($chapterRows as $ch) {
            $canRename = $viewer !== null
                && $ch->character_id !== null
                && isset($ownerSubMap[$ch->character_id])
                && (string) $ownerSubMap[$ch->character_id] === $viewer->sub;

            $stat = $chapterStats[$ch->id] ?? ['count' => 0];
            $avatarAtTs = (int) ($ch->end_star_timestamp ?: $ch->start_star_timestamp);
            $formatted[] = $this->formatChapter(
                $ch,
                $viewerLocale,
                $canRename,
                (int) $stat['count'],
                $this->resolveSanitizedAvatarAt($npcAvatars, $avatarAtTs),
            );
        }

        usort($formatted, static function (array $a, array $b): int {
            $cmp = ((int) $a['start_star_timestamp']) <=> ((int) $b['start_star_timestamp']);
            if ($cmp !== 0) {
                return $cmp;
            }
            if (! empty($a['is_virtual_past_notes']) && empty($b['is_virtual_past_notes'])) {
                return -1;
            }
            if (empty($a['is_virtual_past_notes']) && ! empty($b['is_virtual_past_notes'])) {
                return 1;
            }

            return strcmp((string) $a['id'], (string) $b['id']);
        });

        return $formatted;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatChapter(
        Chapter $ch,
        string $viewerLocale,
        bool $canRename,
        int $entryCount,
        ?string $avatarUrl,
    ): array {
        $custom = trim((string) ($ch->title_custom ?? ''));
        $translations = is_array($ch->title_translations) ? $ch->title_translations : [];
        $canonical = trim((string) ($ch->title_canonical ?? ''));
        $locName = trim((string) ($ch->location_name ?? ''));

        $displayTitle = '';
        if ($custom !== '') {
            $displayTitle = $custom;
        } elseif (isset($translations[$viewerLocale]) && trim((string) $translations[$viewerLocale]) !== '') {
            $displayTitle = trim((string) $translations[$viewerLocale]);
        } elseif ($canonical !== '') {
            $displayTitle = $canonical;
        } else {
            $prefix = self::UNTITLED_CHAPTER_PREFIX[$viewerLocale] ?? self::UNTITLED_CHAPTER_PREFIX['en'];
            $displayTitle = $locName !== '' ? "{$prefix} · {$locName}" : $prefix;
        }

        $startTs = (int) ($ch->start_star_timestamp ?? 0);
        $endTs = (int) ($ch->end_star_timestamp ?? $startTs);

        return [
            'id' => (string) $ch->id,
            'world_id' => (string) $ch->world_id,
            'room_id' => (string) $ch->room_id,
            'character_id' => $ch->character_id !== null ? (string) $ch->character_id : null,
            'location_id' => $ch->location_id !== null ? (string) $ch->location_id : null,
            'location_name' => $locName !== '' ? $locName : null,
            'title' => $displayTitle,
            'title_canonical' => $canonical !== '' ? $canonical : null,
            'title_custom' => $custom !== '' ? $custom : null,
            'is_custom_title' => $custom !== '',
            'is_virtual_past_notes' => false,
            'can_rename' => $canRename,
            'start_star_timestamp' => $startTs,
            'end_star_timestamp' => $endTs,
            'start_star_time' => $startTs > 0 ? StarCalendar::fromTimestamp($startTs) : null,
            'end_star_time' => $endTs > 0 ? StarCalendar::fromTimestamp($endTs) : null,
            'avatar_url' => $avatarUrl,
            'entry_count' => $entryCount,
        ];
    }

    /**
     * Fetch chronological entries via composite cursor (star_timestamp ASC, message_id ASC).
     * Strictly NO OFFSET.
     *
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     has_more: bool,
     *     next_cursor: ?array{after_star_ts: int, after_id: string}
     * }
     */
    private function fetchChronologicalEntries(
        string $worldId,
        string $entityType,
        string $entityId,
        string $viewerLocale,
        ?string $chapterId,
        ?int $afterStarTs,
        ?string $afterId,
        int $limit,
    ): array {
        if (! Schema::hasTable('story_participants') || ! Schema::hasTable('chat_messages')) {
            return ['entries' => [], 'has_more' => false, 'next_cursor' => null];
        }

        $query = DB::table('story_participants as sp')
            ->join('chat_messages as cm', 'cm.id', '=', 'sp.message_id')
            ->where('sp.world_id', $worldId)
            ->where('sp.entity_type', $entityType)
            ->where('sp.entity_id', $entityId);

        if ($chapterId === 'past_notes') {
            $query->whereNull('cm.chapter_id');
        } elseif ($chapterId !== null && trim($chapterId) !== '') {
            $query->where('cm.chapter_id', trim($chapterId));
        }

        if ($afterStarTs !== null && $afterId !== null && trim($afterId) !== '') {
            $cleanAfterId = trim($afterId);
            $query->where(static function ($q) use ($afterStarTs, $cleanAfterId): void {
                $q->where('sp.star_timestamp', '>', $afterStarTs)
                    ->orWhere(static function ($q2) use ($afterStarTs, $cleanAfterId): void {
                        $q2->where('sp.star_timestamp', '=', $afterStarTs)
                            ->where('sp.message_id', '>', $cleanAfterId);
                    });
            });
        } elseif ($afterId !== null && trim($afterId) !== '') {
            $query->where('sp.message_id', '>', trim($afterId));
        }

        $rows = $query
            ->orderBy('sp.star_timestamp')
            ->orderBy('sp.message_id')
            ->limit($limit + 1)
            ->select([
                'cm.id',
                'cm.world_id',
                'cm.room_id',
                'cm.chapter_id',
                'cm.sender_type',
                'cm.entry_type',
                'cm.sender_id',
                'cm.sender_name',
                'cm.character_id',
                'cm.source_locale',
                'cm.content',
                'cm.original_content',
                'cm.scene_snapshot',
                'cm.star_timestamp',
                'cm.created_at',
                'sp.participant_role',
                'sp.star_timestamp as participant_star_timestamp',
            ])
            ->get();

        $hasMore = $rows->count() > $limit;
        $sliced = $hasMore ? $rows->slice(0, $limit)->values() : $rows->values();

        if ($sliced->isEmpty()) {
            return ['entries' => [], 'has_more' => false, 'next_cursor' => null];
        }

        $messageIds = $sliced->pluck('id')->all();
        $translationMap = [];
        if (Schema::hasTable('chat_message_translations')) {
            $translationMap = ChatMessageTranslation::query()
                ->whereIn('message_id', $messageIds)
                ->where('locale', $viewerLocale)
                ->pluck('translated_content', 'message_id')
                ->all();
        }

        // Resolve observer-view real names for player characters (never expose user_sub/email)
        $charIds = $sliced
            ->filter(static fn (object $r): bool => $r->sender_type === 'user' && (str_starts_with((string) $r->sender_id, 'char:') || trim((string) ($r->character_id ?? '')) !== ''))
            ->map(static fn (object $r): string => str_starts_with((string) $r->sender_id, 'char:')
                ? substr((string) $r->sender_id, 5)
                : trim((string) ($r->character_id ?? '')))
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();
        $characterNames = $charIds !== []
            ? PlayerCharacter::query()->whereIn('id', $charIds)->pluck('name', 'id')->all()
            : [];

        $npcIds = $sliced
            ->filter(static fn (object $r): bool => $r->sender_type === 'npc' && trim((string) ($r->sender_id ?? '')) !== '')
            ->pluck('sender_id')
            ->unique()
            ->values()
            ->all();
        $avatarsByNpc = $this->loadAvatarsGrouped(ActorAvatar::ACTOR_TYPE_NPC, $npcIds);
        $avatarsByChar = $this->loadAvatarsGrouped(ActorAvatar::ACTOR_TYPE_CHARACTER, $charIds);
        $npcBaseRecords = $this->loadNpcBaseIdentityRecords($npcIds);
        $npcIdentityTimelines = $this->loadNpcTimelineStates($worldId, WorldEntityState::ENTITY_NPC_IDENTITY, $npcIds);

        $entries = [];
        foreach ($sliced as $row) {
            $snapshot = is_string($row->scene_snapshot)
                ? (json_decode($row->scene_snapshot, true) ?: null)
                : (is_array($row->scene_snapshot) ? $row->scene_snapshot : null);

            $starTs = (int) ($row->participant_star_timestamp ?: $row->star_timestamp ?: ($snapshot['star_timestamp'] ?? 0));
            $avatarUrl = null;
            if ($row->sender_type === 'npc' && isset($avatarsByNpc[(string) $row->sender_id])) {
                $avatarUrl = ActorAvatar::resolveUrlAt($avatarsByNpc[(string) $row->sender_id], $starTs);
            } elseif ($row->sender_type === 'user') {
                $speakerCharId = str_starts_with((string) $row->sender_id, 'char:')
                    ? substr((string) $row->sender_id, 5)
                    : trim((string) ($row->character_id ?? ''));
                if ($speakerCharId !== '' && isset($avatarsByChar[$speakerCharId])) {
                    $avatarUrl = ActorAvatar::resolveUrlAt($avatarsByChar[$speakerCharId], $starTs);
                }
            }

            $model = new ChatMessage([
                'id' => (string) $row->id,
                'world_id' => (string) ($row->world_id ?: $worldId),
                'room_id' => (string) $row->room_id,
                'chapter_id' => $row->chapter_id,
                'sender_type' => (string) $row->sender_type,
                'entry_type' => (string) ($row->entry_type ?: 'dialogue'),
                'sender_id' => (string) $row->sender_id,
                'sender_name' => $row->sender_name,
                'character_id' => $row->character_id,
                'source_locale' => (string) ($row->source_locale ?: 'en'),
                'content' => (string) $row->content,
                'original_content' => $row->original_content,
                'scene_snapshot' => $snapshot,
                'star_timestamp' => $starTs,
                'created_at' => $row->created_at,
            ]);

            $contract = $model->toContractArray(
                $viewerLocale,
                isset($translationMap[$row->id]) ? (string) $translationMap[$row->id] : null,
                $avatarUrl,
            );

            $senderName = $contract['sender_name'];
            if ($row->sender_type === 'user') {
                $speakerCharId = str_starts_with((string) $row->sender_id, 'char:')
                    ? substr((string) $row->sender_id, 5)
                    : trim((string) ($row->character_id ?? ''));
                if ($speakerCharId !== '' && isset($characterNames[$speakerCharId])) {
                    $realName = trim((string) $characterNames[$speakerCharId]);
                    if ($realName !== '') {
                        $senderName = $realName;
                    }
                }
            } elseif ($row->sender_type === 'npc') {
                $resolvedNpcSender = $this->resolveNpcSenderNameAt(
                    (string) $row->sender_id,
                    (string) ($row->sender_name ?? ''),
                    $starTs,
                    (string) $row->id,
                    $npcBaseRecords,
                    $npcIdentityTimelines,
                    $viewerLocale,
                );
                if ($resolvedNpcSender !== '') {
                    $senderName = $resolvedNpcSender;
                }
            }

            $beatType = is_array($snapshot) && isset($snapshot['beat_type']) ? (string) $snapshot['beat_type'] : null;
            $entryType = trim((string) ($row->entry_type ?? ''));
            if ($entryType === '') {
                $entryType = $row->sender_type === 'narrator'
                    ? 'narration'
                    : ($beatType === 'action_only' ? 'action' : 'dialogue');
            }

            $locationName = is_array($snapshot) && isset($snapshot['location']) ? (string) $snapshot['location'] : null;
            $locationStatus = is_array($snapshot) && isset($snapshot['location_status_label']) && $snapshot['location_status_label'] !== ''
                ? (string) $snapshot['location_status_label']
                : null;

            $safeSenderId = $contract['sender_id'];
            if ($row->sender_type === 'user') {
                $safeSenderId = ($row->character_id !== null && trim((string) $row->character_id) !== '')
                    ? (string) $row->character_id
                    : 'traveler';
            }

            $entries[] = [
                'id' => (string) $row->id,
                'chapter_id' => $row->chapter_id !== null ? (string) $row->chapter_id : null,
                'entry_type' => $entryType,
                'beat_type' => $beatType,
                'participant_role' => (string) ($row->participant_role ?: 'present'),
                'sender_type' => $contract['sender_type'],
                'sender_id' => $safeSenderId,
                'sender_name' => $senderName,
                'sender_avatar_url' => $contract['sender_avatar_url'],
                'content' => $contract['content'],
                'source_locale' => $contract['source_locale'],
                'original_content' => $contract['original_content'],
                'canonical_content' => $contract['canonical_content'],
                'locale' => $contract['locale'],
                'is_translated' => $contract['is_translated'],
                'translation_pending' => $contract['translation_pending'],
                'star_timestamp' => $starTs,
                'star_time' => $starTs > 0 ? StarCalendar::fromTimestamp($starTs) : ($snapshot['star_time'] ?? null),
                'location_name' => $locationName,
                'location_status' => $locationStatus,
                'created_at' => $contract['created_at'],
            ];
        }

        $last = $entries[count($entries) - 1];
        $nextCursor = $hasMore
            ? [
                'after_star_ts' => (int) $last['star_timestamp'],
                'after_id' => (string) $last['id'],
            ]
            : null;

        return [
            'entries' => $entries,
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
        ];
    }

    /**
     * Load sanitized chronological milestones for an NPC storybook:
     * - Public acquaintance / knowledge milestones (with observer-resolved real character name)
     * - Major world events witnessed by this NPC (from world_entity_states where is_major_event = true)
     *
     * @return list<array<string, mixed>>
     */
    private function loadNpcMilestones(string $worldId, string $npcId): array
    {
        $milestones = [];

        if (Schema::hasTable('npc_character_knowledge')) {
            $facts = NpcCharacterKnowledge::query()
                ->where('world_id', $worldId)
                ->where('npc_id', $npcId)
                ->orderBy('learned_star_timestamp')
                ->orderBy('id')
                ->limit(50)
                ->get();

            $targetCharIds = $facts->pluck('target_character_id')->filter()->unique()->values()->all();
            $charNames = $targetCharIds !== []
                ? PlayerCharacter::query()->whereIn('id', $targetCharIds)->pluck('name', 'id')->all()
                : [];

            foreach ($facts as $f) {
                $starTs = (int) ($f->learned_star_timestamp ?? 0);
                $milestones[] = [
                    'id' => (string) $f->id,
                    'kind' => 'knowledge',
                    'fact_category' => (string) $f->fact_category,
                    'summary' => (string) $f->fact_content,
                    'target_character_id' => (string) $f->target_character_id,
                    'target_character_name' => (string) ($charNames[$f->target_character_id] ?? $f->source_actor_name ?: '無名旅人'),
                    'source_type' => (string) $f->source_type,
                    'is_suspected' => (bool) $f->is_suspected,
                    'star_timestamp' => $starTs,
                    'star_time' => is_array($f->learned_star_time)
                        ? $f->learned_star_time
                        : ($starTs > 0 ? StarCalendar::fromTimestamp($starTs) : null),
                ];
            }
        }

        if (Schema::hasTable('world_entity_states')) {
            $majorStates = WorldEntityState::query()
                ->where('world_id', $worldId)
                ->where('is_major_event', true)
                ->where(static function ($q) use ($npcId): void {
                    $q->where(static function ($q2) use ($npcId): void {
                        $q2->where('entity_type', 'npc')->where('entity_id', $npcId);
                    })->orWhere('entity_type', 'location');
                })
                ->orderBy('effective_star_timestamp')
                ->orderBy('id')
                ->limit(30)
                ->get();

            foreach ($majorStates as $st) {
                $starTs = (int) ($st->effective_star_timestamp ?? 0);
                $summary = trim((string) ($st->summary_original ?: $st->summary_en ?: ''));
                if ($summary === '') {
                    continue;
                }
                $milestones[] = [
                    'id' => (string) $st->id,
                    'kind' => 'world_event',
                    'entity_type' => (string) $st->entity_type,
                    'entity_id' => (string) $st->entity_id,
                    'status' => (string) $st->status,
                    'summary' => $summary,
                    'star_timestamp' => $starTs,
                    'star_time' => is_array($st->effective_star_time)
                        ? $st->effective_star_time
                        : ($starTs > 0 ? StarCalendar::fromTimestamp($starTs) : null),
                ];
            }
        }

        usort($milestones, static function (array $a, array $b): int {
            $cmp = ((int) $a['star_timestamp']) <=> ((int) $b['star_timestamp']);

            return $cmp !== 0 ? $cmp : strcmp((string) $a['id'], (string) $b['id']);
        });

        return $milestones;
    }

    /**
     * @return array{
     *     character: array<string, array{entry_count: int, latest_star_timestamp: int}>,
     *     npc: array<string, array{entry_count: int, latest_star_timestamp: int}>
     * }
     */
    private function loadParticipantStats(string $worldId): array
    {
        $out = ['character' => [], 'npc' => []];
        if (! Schema::hasTable('story_participants')) {
            return $out;
        }

        $rows = DB::table('story_participants')
            ->where('world_id', $worldId)
            ->select([
                'entity_type',
                'entity_id',
                DB::raw('COUNT(*) as entry_count'),
                DB::raw('MAX(star_timestamp) as latest_star_timestamp'),
            ])
            ->groupBy('entity_type', 'entity_id')
            ->get();

        foreach ($rows as $row) {
            $type = (string) $row->entity_type;
            if (! isset($out[$type])) {
                continue;
            }
            $out[$type][(string) $row->entity_id] = [
                'entry_count' => (int) $row->entry_count,
                'latest_star_timestamp' => (int) ($row->latest_star_timestamp ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    private function loadCharacterChapterCounts(string $worldId): array
    {
        if (! Schema::hasTable('chapters')) {
            return [];
        }

        return DB::table('chapters')
            ->where('world_id', $worldId)
            ->whereNotNull('character_id')
            ->select(['character_id', DB::raw('COUNT(*) as cnt')])
            ->groupBy('character_id')
            ->pluck('cnt', 'character_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function loadNpcChapterCounts(string $worldId): array
    {
        if (! Schema::hasTable('story_participants') || ! Schema::hasTable('chat_messages')) {
            return [];
        }

        return DB::table('story_participants as sp')
            ->join('chat_messages as cm', 'cm.id', '=', 'sp.message_id')
            ->where('sp.world_id', $worldId)
            ->where('sp.entity_type', 'npc')
            ->whereNotNull('cm.chapter_id')
            ->select(['sp.entity_id', DB::raw('COUNT(DISTINCT cm.chapter_id) as cnt')])
            ->groupBy('sp.entity_id')
            ->pluck('cnt', 'entity_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();
    }

    /**
     * @param  list<string>  $actorIds
     * @return array<string, list<ActorAvatar>>
     */
    private function loadAvatarsGrouped(string $actorType, array $actorIds): array
    {
        if ($actorIds === [] || ! Schema::hasTable('actor_avatars')) {
            return [];
        }

        $rows = ActorAvatar::query()
            ->where('actor_type', $actorType)
            ->whereIn('actor_id', $actorIds)
            ->orderBy('effective_star_timestamp')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row->actor_id][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  list<array<string, mixed>>  $avatars
     */
    private function resolveSanitizedAvatarAt(array $avatars, int $asOfStarTs): ?string
    {
        if ($avatars === []) {
            return null;
        }
        $cap = $asOfStarTs > 0 ? $asOfStarTs : 0;
        $best = null;
        foreach ($avatars as $av) {
            if ((int) ($av['effective_star_timestamp'] ?? 0) <= $cap) {
                $best = (string) ($av['image_url'] ?? '');
            }
        }
        if ($best !== null && $best !== '') {
            return $best;
        }

        $first = (string) ($avatars[0]['image_url'] ?? '');

        return $first !== '' ? $first : null;
    }

    /**
     * Update favorite toggle for a character or NPC storybook using Last-Write-Wins.
     *
     * @return ?array<string, mixed>
     */
    public function upsertFavorite(
        UserContext $viewer,
        string $worldId,
        string $entityType,
        string $entityId,
        bool $isFavorited,
        int $updatedAtMs,
    ): ?array {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        if (! $this->storybookEntityExists($cleanWorldId, $entityType, $entityId)) {
            return null;
        }
        $tsMs = $updatedAtMs > 0 ? $updatedAtMs : $this->nowMs();

        return DB::transaction(function () use ($viewer, $cleanWorldId, $entityType, $entityId, $isFavorited, $tsMs): array {
            $state = $this->findOrNewReadingStateForUpdate($viewer->sub, $cleanWorldId, $entityType, $entityId);
            if ($tsMs >= (int) $state->favorited_updated_at_ms) {
                $state->is_favorited = $isFavorited;
                $state->favorited_updated_at_ms = $tsMs;
                $state->updated_at = now('UTC');
                $state->save();
            }

            return $this->formatReadingState($state);
        });
    }

    /**
     * Update automatic reading progress ribbon using Last-Write-Wins.
     *
     * @return ?array<string, mixed>
     */
    public function upsertProgress(
        UserContext $viewer,
        string $worldId,
        string $entityType,
        string $entityId,
        string $messageId,
        ?int $starTimestamp,
        ?string $chapterId,
        int $updatedAtMs,
    ): ?array {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        if (! $this->storybookEntityExists($cleanWorldId, $entityType, $entityId)) {
            return null;
        }
        $tsMs = $updatedAtMs > 0 ? $updatedAtMs : $this->nowMs();

        return DB::transaction(function () use ($viewer, $cleanWorldId, $entityType, $entityId, $messageId, $starTimestamp, $chapterId, $tsMs): array {
            $state = $this->findOrNewReadingStateForUpdate($viewer->sub, $cleanWorldId, $entityType, $entityId);
            if ($tsMs >= (int) $state->progress_updated_at_ms) {
                $state->last_read_message_id = trim($messageId);
                $state->last_read_star_timestamp = $starTimestamp;
                $state->last_read_chapter_id = ($chapterId !== null && trim($chapterId) !== '') ? trim($chapterId) : null;
                $state->progress_updated_at_ms = $tsMs;
                $state->updated_at = now('UTC');
                $state->save();
            }

            return $this->formatReadingState($state);
        });
    }

    /**
     * Create or update a manual bookmark on a storybook passage using Last-Write-Wins.
     *
     * @return ?array<string, mixed>
     */
    public function upsertBookmark(
        UserContext $viewer,
        string $worldId,
        string $entityType,
        string $entityId,
        string $messageId,
        ?string $chapterId,
        int $starTimestamp,
        ?string $note,
        ?string $excerpt,
        int $updatedAtMs,
    ): ?array {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        if (! $this->storybookEntityExists($cleanWorldId, $entityType, $entityId)) {
            return null;
        }
        $tsMs = $updatedAtMs > 0 ? $updatedAtMs : $this->nowMs();

        return DB::transaction(function () use ($viewer, $cleanWorldId, $entityType, $entityId, $messageId, $chapterId, $starTimestamp, $note, $excerpt, $tsMs): array {
            $bm = $this->upsertBookmarkRow(
                $viewer->sub,
                $cleanWorldId,
                $entityType,
                $entityId,
                trim($messageId),
                $chapterId,
                $starTimestamp,
                $note,
                $excerpt,
                false,
                $tsMs,
            );

            return $this->formatBookmark($bm);
        });
    }

    /**
     * Soft-delete a manual bookmark (tombstone for LWW cross-device sync).
     *
     * @return array{status: int, code?: string, message?: string}
     */
    public function deleteBookmark(UserContext $viewer, string $bookmarkId, int $updatedAtMs): array
    {
        if (! Schema::hasTable('storybook_bookmarks')) {
            return ['status' => 404, 'code' => 'BOOKMARK_NOT_FOUND', 'message' => 'Bookmark not found.'];
        }
        $tsMs = $updatedAtMs > 0 ? $updatedAtMs : $this->nowMs();

        return DB::transaction(function () use ($viewer, $bookmarkId, $tsMs): array {
            $bm = StorybookBookmark::query()->where('id', $bookmarkId)->lockForUpdate()->first();
            if ($bm === null) {
                return ['status' => 404, 'code' => 'BOOKMARK_NOT_FOUND', 'message' => 'Bookmark not found.'];
            }
            if ((string) $bm->user_sub !== $viewer->sub) {
                return ['status' => 403, 'code' => 'FORBIDDEN', 'message' => 'You do not have permission to delete this bookmark.'];
            }
            if ($tsMs >= (int) $bm->client_updated_at_ms) {
                $bm->is_deleted = true;
                $bm->client_updated_at_ms = $tsMs;
                $bm->updated_at = now('UTC');
                $bm->save();
            }

            return ['status' => 200];
        });
    }

    /**
     * Merge guest localStorage shelf states & bookmarks into the authenticated user's cloud shelf using Last-Write-Wins.
     *
     * @param  list<array<string, mixed>>  $states
     * @param  list<array<string, mixed>>  $bookmarks
     * @return array{reading_states: list<array<string, mixed>>, bookmarks: list<array<string, mixed>>}
     */
    public function syncShelf(
        UserContext $viewer,
        string $worldId,
        array $states,
        array $bookmarks,
    ): array {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        if (! Schema::hasTable('storybook_reading_states') || ! Schema::hasTable('storybook_bookmarks')) {
            return ['reading_states' => [], 'bookmarks' => []];
        }

        return DB::transaction(function () use ($viewer, $cleanWorldId, $states, $bookmarks): array {
            foreach ($states as $rawState) {
                $entityType = (string) ($rawState['entity_type'] ?? '');
                $entityId = trim((string) ($rawState['entity_id'] ?? ''));
                if (! in_array($entityType, ['character', 'npc'], true) || $entityId === '') {
                    continue;
                }
                if (! $this->storybookEntityExists($cleanWorldId, $entityType, $entityId)) {
                    continue;
                }

                $state = $this->findOrNewReadingStateForUpdate($viewer->sub, $cleanWorldId, $entityType, $entityId);
                $dirty = ! $state->exists;

                $favTs = (int) ($rawState['favorited_updated_at'] ?? 0);
                if (array_key_exists('is_favorited', $rawState) && $favTs > 0 && $favTs >= (int) $state->favorited_updated_at_ms) {
                    $state->is_favorited = (bool) $rawState['is_favorited'];
                    $state->favorited_updated_at_ms = $favTs;
                    $dirty = true;
                }

                $progTs = (int) ($rawState['progress_updated_at'] ?? 0);
                $msgId = trim((string) ($rawState['last_read_message_id'] ?? ''));
                if ($msgId !== '' && $progTs > 0 && $progTs >= (int) $state->progress_updated_at_ms) {
                    $state->last_read_message_id = $msgId;
                    $state->last_read_star_timestamp = isset($rawState['last_read_star_timestamp'])
                        ? (int) $rawState['last_read_star_timestamp']
                        : null;
                    $chap = trim((string) ($rawState['last_read_chapter_id'] ?? ''));
                    $state->last_read_chapter_id = $chap !== '' ? $chap : null;
                    $state->progress_updated_at_ms = $progTs;
                    $dirty = true;
                }

                if ($dirty) {
                    $state->updated_at = now('UTC');
                    $state->save();
                }
            }

            foreach ($bookmarks as $rawBm) {
                $entityType = (string) ($rawBm['entity_type'] ?? '');
                $entityId = trim((string) ($rawBm['entity_id'] ?? ''));
                $messageId = trim((string) ($rawBm['message_id'] ?? ''));
                if (! in_array($entityType, ['character', 'npc'], true) || $entityId === '' || $messageId === '') {
                    continue;
                }
                if (! $this->storybookEntityExists($cleanWorldId, $entityType, $entityId)) {
                    continue;
                }

                $tsMs = (int) ($rawBm['updated_at'] ?? 0);
                if ($tsMs <= 0) {
                    $tsMs = $this->nowMs();
                }

                $this->upsertBookmarkRow(
                    $viewer->sub,
                    $cleanWorldId,
                    $entityType,
                    $entityId,
                    $messageId,
                    isset($rawBm['chapter_id']) ? (string) $rawBm['chapter_id'] : null,
                    (int) ($rawBm['star_timestamp'] ?? 0),
                    isset($rawBm['note']) ? (string) $rawBm['note'] : null,
                    isset($rawBm['excerpt']) ? (string) $rawBm['excerpt'] : null,
                    (bool) ($rawBm['is_deleted'] ?? false),
                    $tsMs,
                );
            }

            $allStates = StorybookReadingState::query()
                ->where('user_sub', $viewer->sub)
                ->where('world_id', $cleanWorldId)
                ->get()
                ->map(fn (StorybookReadingState $st): array => $this->formatReadingState($st))
                ->values()
                ->all();

            $allBookmarks = StorybookBookmark::query()
                ->where('user_sub', $viewer->sub)
                ->where('world_id', $cleanWorldId)
                ->where('is_deleted', false)
                ->orderBy('star_timestamp')
                ->orderBy('message_id')
                ->get()
                ->map(fn (StorybookBookmark $bm): array => $this->formatBookmark($bm))
                ->values()
                ->all();

            return [
                'reading_states' => $allStates,
                'bookmarks' => $allBookmarks,
            ];
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function attachShelfStateAndSort(string $worldId, string $userSub, array $items): array
    {
        if ($items === [] || ! Schema::hasTable('storybook_reading_states') || ! Schema::hasTable('storybook_bookmarks')) {
            return $items;
        }

        $statesByKey = [];
        $stateRows = StorybookReadingState::query()
            ->where('user_sub', $userSub)
            ->where('world_id', $worldId)
            ->get();
        foreach ($stateRows as $st) {
            $statesByKey["{$st->entity_type}:{$st->entity_id}"] = $st;
        }

        $bookmarkStatsByKey = [];
        $bmAgg = DB::table('storybook_bookmarks')
            ->where('user_sub', $userSub)
            ->where('world_id', $worldId)
            ->where('is_deleted', false)
            ->select([
                'entity_type',
                'entity_id',
                DB::raw('COUNT(*) as cnt'),
                DB::raw('MAX(client_updated_at_ms) as latest_updated_ms'),
            ])
            ->groupBy('entity_type', 'entity_id')
            ->get();
        foreach ($bmAgg as $row) {
            $bookmarkStatsByKey["{$row->entity_type}:{$row->entity_id}"] = [
                'count' => (int) $row->cnt,
                'latest_ms' => (int) ($row->latest_updated_ms ?? 0),
            ];
        }

        $indexed = [];
        foreach ($items as $idx => $item) {
            $key = "{$item['entity_type']}:{$item['entity_id']}";
            /** @var ?StorybookReadingState $st */
            $st = $statesByKey[$key] ?? null;
            $bmStat = $bookmarkStatsByKey[$key] ?? ['count' => 0, 'latest_ms' => 0];

            $isFav = $st !== null && (bool) $st->is_favorited;
            $favTs = $st !== null ? (int) $st->favorited_updated_at_ms : 0;
            $lastMsg = $st !== null && $st->last_read_message_id !== null ? (string) $st->last_read_message_id : null;
            $lastStarTs = $st !== null && $st->last_read_star_timestamp !== null ? (int) $st->last_read_star_timestamp : null;
            $lastChap = $st !== null && $st->last_read_chapter_id !== null ? (string) $st->last_read_chapter_id : null;
            $progTs = $st !== null ? (int) $st->progress_updated_at_ms : 0;

            $enriched = array_merge($item, [
                'is_favorited' => $isFav,
                'favorited_updated_at' => $favTs,
                'last_read_message_id' => $lastMsg,
                'last_read_star_timestamp' => $lastStarTs,
                'last_read_chapter_id' => $lastChap,
                'progress_updated_at' => $progTs,
                'manual_bookmark_count' => $bmStat['count'],
                'latest_bookmark_updated_at' => $bmStat['latest_ms'],
            ]);

            $tier = 4;
            $tierTs = 0;
            if ($isFav) {
                $tier = 1;
                $tierTs = $favTs;
            } elseif ($bmStat['count'] > 0) {
                $tier = 2;
                $tierTs = $bmStat['latest_ms'];
            } elseif ($lastMsg !== null && $lastMsg !== '') {
                $tier = 3;
                $tierTs = $progTs;
            }

            $indexed[] = [
                'tier' => $tier,
                'tier_ts' => $tierTs,
                'orig_idx' => $idx,
                'item' => $enriched,
            ];
        }

        usort($indexed, static function (array $a, array $b): int {
            if ($a['tier'] !== $b['tier']) {
                return $a['tier'] <=> $b['tier'];
            }
            if ($a['tier'] < 4 && $a['tier_ts'] !== $b['tier_ts']) {
                return $b['tier_ts'] <=> $a['tier_ts'];
            }

            return $a['orig_idx'] <=> $b['orig_idx'];
        });

        return array_map(static fn (array $entry): array => $entry['item'], $indexed);
    }

    /**
     * @return ?array<string, mixed>
     */
    private function loadSingleReadingState(string $userSub, string $worldId, string $entityType, string $entityId): ?array
    {
        if (! Schema::hasTable('storybook_reading_states')) {
            return null;
        }
        $st = StorybookReadingState::query()
            ->where('user_sub', $userSub)
            ->where('world_id', $worldId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->first();

        return $st !== null ? $this->formatReadingState($st) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadEntityBookmarks(string $userSub, string $worldId, string $entityType, string $entityId): array
    {
        if (! Schema::hasTable('storybook_bookmarks')) {
            return [];
        }

        return StorybookBookmark::query()
            ->where('user_sub', $userSub)
            ->where('world_id', $worldId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('is_deleted', false)
            ->orderBy('star_timestamp')
            ->orderBy('message_id')
            ->get()
            ->map(fn (StorybookBookmark $bm): array => $this->formatBookmark($bm))
            ->values()
            ->all();
    }

    private function storybookEntityExists(string $worldId, string $entityType, string $entityId): bool
    {
        if ($entityType === 'character') {
            return PlayerCharacter::query()
                ->where('world_id', $worldId)
                ->where('id', $entityId)
                ->exists();
        }
        if ($entityType === 'npc' && Schema::hasTable('npcs')) {
            return DB::table('npcs')
                ->where('world_id', $worldId)
                ->where('id', $entityId)
                ->exists();
        }

        return false;
    }

    private function findOrNewReadingStateForUpdate(
        string $userSub,
        string $worldId,
        string $entityType,
        string $entityId,
    ): StorybookReadingState {
        $existing = StorybookReadingState::query()
            ->where('user_sub', $userSub)
            ->where('world_id', $worldId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return new StorybookReadingState([
            'id' => strtoupper((string) Str::ulid()),
            'user_sub' => $userSub,
            'world_id' => $worldId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'is_favorited' => false,
            'favorited_updated_at_ms' => 0,
            'progress_updated_at_ms' => 0,
            'created_at' => now('UTC'),
        ]);
    }

    private function upsertBookmarkRow(
        string $userSub,
        string $worldId,
        string $entityType,
        string $entityId,
        string $messageId,
        ?string $chapterId,
        int $starTimestamp,
        ?string $note,
        ?string $excerpt,
        bool $isDeleted,
        int $updatedAtMs,
    ): StorybookBookmark {
        $existing = StorybookBookmark::query()
            ->where('user_sub', $userSub)
            ->where('world_id', $worldId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('message_id', $messageId)
            ->lockForUpdate()
            ->first();

        $cleanChapter = ($chapterId !== null && trim($chapterId) !== '') ? trim($chapterId) : null;
        $cleanNote = ($note !== null && trim($note) !== '') ? mb_substr(trim($note), 0, 160) : null;
        $cleanExcerpt = ($excerpt !== null && trim($excerpt) !== '') ? mb_substr(trim($excerpt), 0, 240) : null;

        if ($existing === null) {
            $bm = new StorybookBookmark([
                'id' => strtoupper((string) Str::ulid()),
                'user_sub' => $userSub,
                'world_id' => $worldId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'message_id' => $messageId,
                'chapter_id' => $cleanChapter,
                'star_timestamp' => max(0, $starTimestamp),
                'note' => $cleanNote,
                'excerpt' => $cleanExcerpt,
                'is_deleted' => $isDeleted,
                'client_updated_at_ms' => $updatedAtMs,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $bm->save();

            return $bm;
        }

        if ($updatedAtMs >= (int) $existing->client_updated_at_ms) {
            $existing->chapter_id = $cleanChapter ?? $existing->chapter_id;
            if ($starTimestamp > 0) {
                $existing->star_timestamp = $starTimestamp;
            }
            if (! $isDeleted) {
                $existing->note = $cleanNote;
                if ($cleanExcerpt !== null) {
                    $existing->excerpt = $cleanExcerpt;
                }
            }
            $existing->is_deleted = $isDeleted;
            $existing->client_updated_at_ms = $updatedAtMs;
            $existing->updated_at = now('UTC');
            $existing->save();
        }

        return $existing;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatReadingState(StorybookReadingState $st): array
    {
        return [
            'entity_type' => (string) $st->entity_type,
            'entity_id' => (string) $st->entity_id,
            'world_id' => (string) $st->world_id,
            'is_favorited' => (bool) $st->is_favorited,
            'favorited_updated_at' => (int) $st->favorited_updated_at_ms,
            'last_read_message_id' => $st->last_read_message_id !== null ? (string) $st->last_read_message_id : null,
            'last_read_star_timestamp' => $st->last_read_star_timestamp !== null ? (int) $st->last_read_star_timestamp : null,
            'last_read_chapter_id' => $st->last_read_chapter_id !== null ? (string) $st->last_read_chapter_id : null,
            'progress_updated_at' => (int) $st->progress_updated_at_ms,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBookmark(StorybookBookmark $bm): array
    {
        return [
            'id' => (string) $bm->id,
            'entity_type' => (string) $bm->entity_type,
            'entity_id' => (string) $bm->entity_id,
            'world_id' => (string) $bm->world_id,
            'message_id' => (string) $bm->message_id,
            'chapter_id' => $bm->chapter_id !== null ? (string) $bm->chapter_id : null,
            'star_timestamp' => (int) $bm->star_timestamp,
            'note' => $bm->note !== null ? (string) $bm->note : null,
            'excerpt' => $bm->excerpt !== null ? (string) $bm->excerpt : null,
            'updated_at' => (int) $bm->client_updated_at_ms,
        ];
    }

    private function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}
