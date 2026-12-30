<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Services;

use App\Modules\ChatHotPath\Models\ActorAvatar;
use App\Modules\Economy\Models\Currency;
use App\Modules\Economy\Models\InventoryItem;
use App\Modules\Economy\Models\ItemTemplate;
use App\Modules\Economy\Models\Wallet;
use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\PlayerIdentity\Models\NpcMemorySummary;
use App\Modules\PlayerIdentity\Models\NpcPlayerRelationship;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Modules\PlayerIdentity\Support\RaceAttributeCalculator;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\Location;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single Source of Truth backend service for the /admin World Inspector Console.
 * Both the Vue /admin console and Antigravity Debug Agent read identical computed
 * time-slice snapshots, effective personality modifiers, lifespan mortality bars,
 * and dual-color (<= T vs > T) causal event timelines from this service.
 */
final class AdminInspectorService
{
    private const int DEFAULT_ERRAND_TIMEOUT_MINUTES = 180;

    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    /** @var array<string, bool> */
    private static array $columnExistsCache = [];

    /**
     * @param  array{
     *     world_id?: string,
     *     q?: string,
     *     entity_kind?: string,
     *     status?: string,
     *     as_of_character_id?: ?string,
     *     as_of_star_timestamp?: ?int,
     *     sort_by?: string
     * }  $filters
     * @return array<string, mixed>
     */
    public function listNpcs(array $filters = []): array
    {
        $worldId = trim((string) ($filters['world_id'] ?? World::DEFAULT_WORLD_ID)) ?: World::DEFAULT_WORLD_ID;
        $search = mb_strtolower(trim((string) ($filters['q'] ?? '')));
        $kindFilter = trim((string) ($filters['entity_kind'] ?? 'all')) ?: 'all';
        $statusFilter = trim((string) ($filters['status'] ?? 'all')) ?: 'all';
        $sortBy = trim((string) ($filters['sort_by'] ?? 'star_time')) === 'created_at' ? 'created_at' : 'star_time';

        $characters = $this->loadWorldCharacters($worldId);
        $anchor = $this->resolveAnchor($worldId, $filters['as_of_character_id'] ?? null, $filters['as_of_star_timestamp'] ?? null, $sortBy, $characters);
        $anchorTs = $anchor['as_of_star_timestamp'];
        $evalTs = $this->resolveEvalTimestamp($anchorTs, $characters);

        if (! $this->hasTableCached('npcs')) {
            return [
                'meta' => [
                    'world_id' => $worldId,
                    'anchor' => $anchor,
                    'characters' => $characters,
                    'worlds' => $this->loadAvailableWorlds(),
                    'counts' => ['total' => 0, 'sentient' => 0, 'creature' => 0, 'present' => 0, 'errand' => 0, 'departed' => 0, 'dead' => 0],
                ],
                'data' => [],
            ];
        }

        $npcRows = DB::table('npcs')
            ->where('world_id', $worldId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();

        $npcIds = array_map(static fn (object $r): string => (string) $r->id, $npcRows);
        $multiStates = $this->loadEntityStatesGroupedByTypes($worldId, [
            WorldEntityState::ENTITY_NPC,
            WorldEntityState::ENTITY_NPC_IDENTITY,
            WorldEntityState::ENTITY_NPC_APPEARANCE,
        ], $npcIds);
        $statesByNpc = $multiStates[WorldEntityState::ENTITY_NPC] ?? [];
        $identityStatesByNpc = $multiStates[WorldEntityState::ENTITY_NPC_IDENTITY] ?? [];
        $appearanceStatesByNpc = $multiStates[WorldEntityState::ENTITY_NPC_APPEARANCE] ?? [];
        $avatarsByNpc = $this->loadAvatarsGrouped($worldId, $npcIds);
        $locationsById = $this->loadLocationNameMap($worldId);

        $relCounts = $this->countByNpc('npc_player_relationships', $worldId, $npcIds);
        $knowledgeCounts = $this->countByNpc('npc_character_knowledge', $worldId, $npcIds);
        $walletCounts = $this->countOwnerRows('wallets', $worldId, 'npc', $npcIds);
        $heldItemCounts = $this->countOwnerRows('inventories', $worldId, 'npc', $npcIds);
        $msgCounts = $this->countNpcMessages($npcIds);

        $counts = [
            'total' => 0,
            'sentient' => 0,
            'creature' => 0,
            'characters' => count($characters),
            'present' => 0,
            'errand' => 0,
            'departed' => 0,
            'dead' => 0,
        ];
        $items = [];

        foreach ($npcRows as $row) {
            $npcId = (string) $row->id;
            $entityKind = $this->normalizeEntityKind($row->entity_kind ?? 'sentient');
            if ($kindFilter !== 'all' && $entityKind !== $kindFilter) {
                continue;
            }

            $npcStates = $statesByNpc[$npcId] ?? [];
            $idStates = $identityStatesByNpc[$npcId] ?? [];
            $appStates = $appearanceStatesByNpc[$npcId] ?? [];
            $avatars = $avatarsByNpc[$npcId] ?? [];

            $identityProj = $this->projectIdentityAt($row, $idStates, $anchorTs, $anchor['as_of_character_id']);
            $appearanceSummary = $this->projectAppearanceSummaryAt($row, $appStates, $anchorTs);
            $lifespan = $this->buildLifespanSnapshot($row, $npcStates, $anchorTs, $evalTs);
            $presence = $this->projectPresenceAt($row, $npcStates, $locationsById, $anchorTs, $evalTs, $lifespan);
            $avatarUrl = $this->resolveAvatarUrlForTimestamp($row, $avatars, $anchorTs);

            $translations = $this->decodeJson($row->translations ?? null, []);
            $personality = $this->normalizePersonality($this->decodeJson($row->personality_profile ?? null, []), (string) ($row->rpg_class ?? ''));
            $mobilityProf = $this->decodeJson($row->mobility_profile ?? null, []);

            if ($search !== '') {
                $haystack = implode(' ', array_filter([
                    $npcId,
                    (string) ($row->name ?? ''),
                    (string) ($row->canonical_name ?? ''),
                    $identityProj['effective_name'],
                    $identityProj['effective_canonical_name'],
                    (string) ($row->race ?? ''),
                    (string) ($row->rpg_class ?? ''),
                    implode(' ', $identityProj['aliases']),
                    implode(' ', array_values(array_map('strval', $translations))),
                ]));
                if (! str_contains(mb_strtolower($haystack), $search)) {
                    continue;
                }
            }

            $bucketStatus = $this->classifyFilterStatus($presence['status'], $lifespan['mortality_status']);
            $counts['total']++;
            $counts[$entityKind] = ($counts[$entityKind] ?? 0) + 1;
            if (isset($counts[$bucketStatus])) {
                $counts[$bucketStatus]++;
            }

            if ($statusFilter !== 'all' && $bucketStatus !== $statusFilter) {
                continue;
            }

            $items[] = [
                'id' => $npcId,
                'world_id' => (string) ($row->world_id ?: $worldId),
                'canonical_name' => (string) ($row->canonical_name ?? ''),
                'base_name' => (string) ($row->name ?? ''),
                'effective_name' => $identityProj['effective_name'],
                'effective_canonical_name' => $identityProj['effective_canonical_name'],
                'identity_isolated_reason' => $identityProj['isolated_reason'],
                'translations' => $translations,
                'aliases' => $identityProj['aliases'],
                'entity_kind' => $entityKind,
                'can_speak' => (bool) ($row->can_speak ?? ($entityKind === 'sentient')),
                'race' => (string) ($row->race ?? ''),
                'gender' => (string) ($row->gender ?? ''),
                'body_type' => (string) ($row->body_type ?? ''),
                'size_tier' => (string) ($row->size_tier ?? 'medium'),
                'rpg_class' => (string) ($row->rpg_class ?? ''),
                'mobility' => (string) ($row->mobility ?? 'anchored'),
                'companion_tier' => $row->companion_tier ?? null,
                'companion_purpose' => $row->companion_purpose ?? null,
                'is_dynamic' => (bool) ($row->is_dynamic ?? false),
                'home_location' => (string) ($row->home_location ?? ''),
                'effective_location_id' => $presence['location_id'],
                'effective_location_name' => $presence['location_name'],
                'presence_status' => $presence['status'],
                'filter_status' => $bucketStatus,
                'errand_projection' => $presence['errand_progress'],
                'lifespan' => $lifespan,
                'avatar_url' => $avatarUrl,
                'visual_seed' => isset($row->visual_seed) ? (int) $row->visual_seed : null,
                'appearance_summary' => $appearanceSummary,
                'personality_profile' => $personality,
                'charm_profile' => [
                    'base_allure' => $row->base_allure !== null ? (int) $row->base_allure : null,
                    'base_presence' => $row->base_presence !== null ? (int) $row->base_presence : null,
                    'base_threat' => $row->base_threat !== null ? (int) $row->base_threat : null,
                ],
                'mobility_profile' => $mobilityProf !== [] ? $mobilityProf : null,
                'current_activity' => $row->current_activity ?? null,
                'activity_state' => $row->activity_state ?? null,
                'life_goal' => $row->life_goal ?? null,
                'short_term_goal' => $row->short_term_goal ?? null,
                'counts' => [
                    'relationships' => $relCounts[$npcId] ?? 0,
                    'knowledge' => $knowledgeCounts[$npcId] ?? 0,
                    'wallets' => $walletCounts[$npcId] ?? 0,
                    'held_items' => $heldItemCounts[$npcId] ?? 0,
                    'messages' => $msgCounts[$npcId] ?? 0,
                ],
                'created_at' => $this->toIso8601($row->created_at ?? null),
                'updated_at' => $this->toIso8601($row->updated_at ?? null),
            ];
        }

        return [
            'meta' => [
                'world_id' => $worldId,
                'anchor' => $anchor,
                'characters' => $characters,
                'worlds' => $this->loadAvailableWorlds(),
                'counts' => $counts,
            ],
            'data' => $items,
        ];
    }

    /**
     * @param  array{
     *     world_id?: ?string,
     *     as_of_character_id?: ?string,
     *     as_of_star_timestamp?: ?int,
     *     sort_by?: string,
     *     dialogue_character_id?: ?string
     * }  $options
     * @return ?array<string, mixed>
     */
    public function inspectNpc(string $npcId, array $options = []): ?array
    {
        if (! $this->hasTableCached('npcs')) {
            return null;
        }

        $query = DB::table('npcs')->where('id', $npcId);
        if (! empty($options['world_id'])) {
            $query->where('world_id', trim((string) $options['world_id']));
        }
        $row = $query->first();
        if ($row === null) {
            return null;
        }

        $worldId = (string) ($row->world_id ?: World::DEFAULT_WORLD_ID);
        $sortBy = trim((string) ($options['sort_by'] ?? 'star_time')) === 'created_at' ? 'created_at' : 'star_time';
        $dialogueCharFilter = ! empty($options['dialogue_character_id']) ? trim((string) $options['dialogue_character_id']) : null;

        $characters = $this->loadWorldCharacters($worldId);
        $charNameMap = [];
        foreach ($characters as $c) {
            $charNameMap[$c['id']] = $c['name'];
        }
        $npcNameMap = $this->loadNpcNameMap($worldId);
        $locationsById = $this->loadLocationNameMap($worldId);

        $anchor = $this->resolveAnchor(
            $worldId,
            $options['as_of_character_id'] ?? null,
            $options['as_of_star_timestamp'] ?? null,
            $sortBy,
            $characters,
        );
        $anchorTs = $anchor['as_of_star_timestamp'];

        // Load all append-only timeline states for this NPC in 2 consolidated queries
        $entityTypes = [
            WorldEntityState::ENTITY_NPC,
            WorldEntityState::ENTITY_NPC_IDENTITY,
            WorldEntityState::ENTITY_NPC_APPEARANCE,
            WorldEntityState::ENTITY_ACTOR_TRAINING,
            WorldEntityState::ENTITY_ACTOR_EXTERNAL_BONUS,
            WorldEntityState::ENTITY_ACTOR_APPEARANCE_STATE,
            WorldEntityState::ENTITY_MOUNT_COOLDOWN,
        ];
        $groupedEntityStates = $this->loadEntityStatesForEntityByTypes($worldId, $entityTypes, $npcId);
        $npcStates = $groupedEntityStates[WorldEntityState::ENTITY_NPC] ?? [];
        $identityStates = $groupedEntityStates[WorldEntityState::ENTITY_NPC_IDENTITY] ?? [];
        $appearanceStates = $groupedEntityStates[WorldEntityState::ENTITY_NPC_APPEARANCE] ?? [];
        $trainingStates = $groupedEntityStates[WorldEntityState::ENTITY_ACTOR_TRAINING] ?? [];
        $externalBonusStates = $groupedEntityStates[WorldEntityState::ENTITY_ACTOR_EXTERNAL_BONUS] ?? [];
        $mutableAppearanceStates = $groupedEntityStates[WorldEntityState::ENTITY_ACTOR_APPEARANCE_STATE] ?? [];
        $cooldownStates = $groupedEntityStates[WorldEntityState::ENTITY_MOUNT_COOLDOWN] ?? [];

        $sharedStates = $this->loadAllStatesByTypes($worldId, [
            WorldEntityState::ENTITY_NPC_RELATION,
            WorldEntityState::ENTITY_ITEM,
        ]);
        $npcRelationStates = array_values(array_filter(
            $sharedStates[WorldEntityState::ENTITY_NPC_RELATION] ?? [],
            static fn (array $st): bool => trim((string) ($st['state_payload']['npc_id'] ?? '')) === $npcId,
        ));
        $allItemStates = $sharedStates[WorldEntityState::ENTITY_ITEM] ?? [];
        $avatars = $this->loadAvatars($worldId, $npcId);

        $evalTs = $this->resolveEvalTimestamp($anchorTs, $characters, array_merge(
            $npcStates,
            $identityStates,
            $appearanceStates,
        ));

        $lifespan = $this->buildLifespanSnapshot($row, $npcStates, $anchorTs, $evalTs);
        $identityProj = $this->projectIdentityAt($row, $identityStates, $anchorTs, $anchor['as_of_character_id']);
        $appearanceSummary = $this->projectAppearanceSummaryAt($row, $appearanceStates, $anchorTs);
        $presence = $this->projectPresenceAt($row, $npcStates, $locationsById, $anchorTs, $evalTs, $lifespan);
        $physical = $this->buildPhysicalSnapshot($row, $mutableAppearanceStates, $lifespan, $anchorTs, $evalTs);
        $attributes = $this->buildAttributesSnapshot($row, $trainingStates, $externalBonusStates, $anchorTs, $evalTs);
        $personality = $this->normalizePersonality($this->decodeJson($row->personality_profile ?? null, []), (string) ($row->rpg_class ?? ''));
        $personality['surface_persona'] = (string) ($row->surface_persona ?? '');
        $personality['anomalies'] = $this->decodeJson($row->anomalies ?? null, []);
        $mobility = $this->buildMobilitySnapshot($row, $cooldownStates, $anchorTs, $evalTs);

        // Goals (base + <= T short_term_goal evolution)
        $effectiveShortTermGoal = (string) ($row->short_term_goal ?? '');
        foreach ($npcStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            if ($anchorTs !== null && $effTs > $anchorTs) {
                continue;
            }
            $goal = trim((string) ($st['state_payload']['short_term_goal'] ?? ''));
            if ($goal !== '') {
                $effectiveShortTermGoal = $goal;
            }
        }

        // Panel 2: Relationships (NPC -> Character and NPC -> NPC)
        $relationshipsPanel = $this->buildRelationshipsPanel(
            $worldId,
            $npcId,
            $personality,
            $npcRelationStates,
            $charNameMap,
            $npcNameMap,
            $anchorTs,
        );

        $effectivePersonalityForAnchor = null;
        if ($anchor['as_of_character_id'] !== null) {
            $matchedRel = null;
            foreach ($relationshipsPanel['character_relationships'] as $rel) {
                if ($rel['target_id'] === $anchor['as_of_character_id']) {
                    $matchedRel = $rel;
                    break;
                }
            }
            $aff = $matchedRel !== null ? (int) $matchedRel['affinity'] : 0;
            $tr = $matchedRel !== null ? (int) $matchedRel['trust'] : 0;
            $effectivePersonalityForAnchor = self::computeEffectivePersonality($personality, $aff, $tr);
        }

        // Panel 3: Independent Knowledge
        $knowledgeList = $this->buildKnowledgeList($worldId, $npcId, $charNameMap, $anchorTs, $sortBy);
        $knowledgeGrouped = [];
        foreach ($knowledgeList as $kItem) {
            $cid = $kItem['target_character_id'];
            if (! isset($knowledgeGrouped[$cid])) {
                $knowledgeGrouped[$cid] = [
                    'character_id' => $cid,
                    'character_name' => $kItem['target_character_name'],
                    'entries' => [],
                ];
            }
            $knowledgeGrouped[$cid]['entries'][] = $kItem;
        }

        // Panel 4: Cross-Character Dialogues & Memory Summaries
        $dialoguesPanel = $this->buildDialoguesAndMemoriesPanel(
            $worldId,
            $npcId,
            $charNameMap,
            $anchorTs,
            $sortBy,
            $dialogueCharFilter,
        );

        // Panel 5: Wallets, Current Inventories, Historical Item Provenance, Spatial Trajectory
        $assetsPanel = $this->buildAssetsAndTrajectoryPanel(
            $worldId,
            $npcId,
            $npcStates,
            $allItemStates,
            $charNameMap,
            $npcNameMap,
            $locationsById,
            $anchorTs,
            $sortBy,
        );

        // Unified Append-Only Causal Event Stream + Keyframe Scrubber
        $timelineEvents = $this->buildUnifiedTimelineEvents(
            $row,
            $lifespan,
            $npcStates,
            $identityStates,
            $appearanceStates,
            $trainingStates,
            $externalBonusStates,
            $mutableAppearanceStates,
            $cooldownStates,
            $npcRelationStates,
            $avatars,
            $knowledgeList,
            $dialoguesPanel['dialogues'],
            $assetsPanel['item_events'],
            $charNameMap,
            $npcNameMap,
            $locationsById,
            $anchorTs,
            $sortBy,
        );

        $keyframes = $this->buildKeyframes($row, $lifespan, $timelineEvents, $anchorTs);

        $entityKind = $this->normalizeEntityKind($row->entity_kind ?? 'sentient');

        return [
            'meta' => [
                'world_id' => $worldId,
                'anchor' => $anchor,
                'eval_star_timestamp' => $evalTs,
                'eval_star_label' => self::formatStarLabel($evalTs),
                'available_characters' => $characters,
                'keyframes' => $keyframes,
            ],
            'snapshot' => [
                'identity' => [
                    'id' => $npcId,
                    'world_id' => $worldId,
                    'entity_kind' => $entityKind,
                    'can_speak' => (bool) ($row->can_speak ?? ($entityKind === 'sentient')),
                    'canonical_name' => (string) ($row->canonical_name ?? ''),
                    'base_name' => (string) ($row->name ?? ''),
                    'effective_name' => $identityProj['effective_name'],
                    'effective_canonical_name' => $identityProj['effective_canonical_name'],
                    'identity_isolated_reason' => $identityProj['isolated_reason'],
                    'translations' => $this->decodeJson($row->translations ?? null, []),
                    'aliases' => $identityProj['aliases'],
                    'race' => (string) ($row->race ?? ''),
                    'gender' => (string) ($row->gender ?? ''),
                    'body_type' => (string) ($row->body_type ?? ''),
                    'size_tier' => (string) ($row->size_tier ?? 'medium'),
                    'rpg_class' => (string) ($row->rpg_class ?? ''),
                    'mobility' => (string) ($row->mobility ?? 'anchored'),
                    'companion_tier' => $row->companion_tier ?? null,
                    'companion_purpose' => $row->companion_purpose ?? null,
                    'is_dynamic' => (bool) ($row->is_dynamic ?? false),
                    'spawned_room_id' => $row->spawned_room_id ?? null,
                    'home_location' => (string) ($row->home_location ?? ''),
                    'avatar_url' => $this->resolveAvatarUrlForTimestamp($row, $avatars, $anchorTs),
                    'visual_seed' => isset($row->visual_seed) ? (int) $row->visual_seed : null,
                ],
                'presence' => $presence,
                'lifespan' => $lifespan,
                'physical' => $physical,
                'attributes' => $attributes,
                'charm_profile' => [
                    'base_allure' => $row->base_allure !== null ? (int) $row->base_allure : null,
                    'base_presence' => $row->base_presence !== null ? (int) $row->base_presence : null,
                    'base_threat' => $row->base_threat !== null ? (int) $row->base_threat : null,
                ],
                'mobility_profile' => $mobility,
                'personality' => $personality,
                'effective_personality_for_anchor' => $effectivePersonalityForAnchor,
                'goals_and_persona' => [
                    'persona_prompt' => (string) ($row->persona_prompt ?? ''),
                    'speaking_style' => (string) ($row->speaking_style ?? ''),
                    'outward_demeanor' => (string) ($row->outward_demeanor ?? ''),
                    'inner_motivation' => (string) ($row->inner_motivation ?? ''),
                    'life_goal' => (string) ($row->life_goal ?? ''),
                    'current_activity' => (string) ($row->current_activity ?? ''),
                    'activity_state' => (string) ($row->activity_state ?? ''),
                    'base_short_term_goal' => (string) ($row->short_term_goal ?? ''),
                    'effective_short_term_goal' => $effectiveShortTermGoal,
                    'appearance_summary_base' => (string) ($row->appearance_summary ?? ''),
                    'effective_appearance_summary' => $appearanceSummary,
                    'appearance_seed_prompt' => (string) ($row->appearance_seed_prompt ?? ''),
                    'initial_attire_en' => (string) ($row->initial_attire_en ?? ''),
                ],
                'identity_records' => $this->tagTimelineStates($identityStates, $anchorTs, $anchor['as_of_character_id']),
                'appearance_records' => $this->tagTimelineStates($appearanceStates, $anchorTs),
                'avatars' => $this->buildAvatarGallery($avatars, $anchorTs),
                'relationships' => $relationshipsPanel,
                'knowledge' => [
                    'grouped_by_character' => array_values($knowledgeGrouped),
                    'items' => $knowledgeList,
                ],
                'dialogues_and_memories' => $dialoguesPanel,
                'assets_and_trajectory' => [
                    'wallets' => $assetsPanel['wallets'],
                    'current_inventories' => $assetsPanel['current_inventories'],
                    'historical_items' => $assetsPanel['historical_items'],
                    'spatial_trajectory' => $assetsPanel['spatial_trajectory'],
                ],
            ],
            'timeline_events' => $timelineEvents,
        ];
    }

    /**
     * List all player characters in a world with summary stats, lifespan, and asset counts.
     *
     * @param  array{
     *     world_id?: string,
     *     q?: string,
     *     as_of_star_timestamp?: ?int,
     *     sort_by?: string
     * }  $filters
     * @return array<string, mixed>
     */
    public function listCharacters(array $filters = []): array
    {
        $worldId = trim((string) ($filters['world_id'] ?? World::DEFAULT_WORLD_ID)) ?: World::DEFAULT_WORLD_ID;
        $search = mb_strtolower(trim((string) ($filters['q'] ?? '')));
        $anchorTs = isset($filters['as_of_star_timestamp']) && $filters['as_of_star_timestamp'] !== null
            ? (int) $filters['as_of_star_timestamp']
            : null;
        $sortBy = ($filters['sort_by'] ?? 'star_time') === 'created_at' ? 'created_at' : 'star_time';

        $characters = $this->loadWorldCharacters($worldId);
        $anchor = $this->resolveAnchor($worldId, null, $anchorTs, $sortBy, $characters);

        $rows = $this->hasTableCached('player_characters')
            ? DB::table('player_characters')
                ->where('world_id', $worldId)
                ->orderByDesc('is_active')
                ->orderByDesc('updated_at')
                ->get()
                ->all()
            : [];

        $charIds = array_map(static fn (object $r): string => (string) $r->id, $rows);
        $avatarsByChar = $this->loadAvatarsGrouped($worldId, $charIds, ActorAvatar::ACTOR_TYPE_CHARACTER);
        $walletCounts = $this->countOwnerRows('wallets', $worldId, Wallet::OWNER_CHARACTER, $charIds);
        $heldItemCounts = $this->countOwnerRows('inventories', $worldId, InventoryItem::OWNER_CHARACTER, $charIds);

        $npcCounts = ['sentient' => 0, 'creature' => 0];
        if ($this->hasTableCached('npcs')) {
            $npcRows = DB::table('npcs')->where('world_id', $worldId)->select(['entity_kind'])->get();
            foreach ($npcRows as $nr) {
                $k = $this->normalizeEntityKind($nr->entity_kind ?? 'sentient');
                $npcCounts[$k] = ($npcCounts[$k] ?? 0) + 1;
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $charId = (string) $row->id;
            $vis = $this->decodeJson($row->visibility_profile ?? null, []);
            $race = (string) ($vis['race'] ?? '人類');
            $gender = (string) ($vis['gender'] ?? '未指定');
            $bodyType = (string) ($vis['body_type'] ?? '一般體型');
            $startingLocation = (string) ($row->starting_location ?? '');
            $currentTs = (int) ($row->current_star_timestamp ?? 0);
            $evalTs = $anchorTs ?? ($currentTs > 0 ? $currentTs : StarCalendar::toTimestamp(StarCalendar::defaultStartTime()));

            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $charId,
                    (string) ($row->name ?? ''),
                    (string) ($row->user_sub ?? ''),
                    $race,
                    $gender,
                    $startingLocation,
                ])));
                if (! str_contains($haystack, $search)) {
                    continue;
                }
            }

            $lifespanRow = (object) [
                'age_at_spawn' => isset($row->age) ? (int) $row->age : 20,
                'natural_lifespan_years' => isset($row->natural_lifespan_years) ? (int) $row->natural_lifespan_years : 100,
                'birth_star_timestamp' => $row->birth_star_timestamp ?? null,
                'expected_death_star_timestamp' => null,
                'death_star_timestamp' => null,
            ];
            $lifespan = $this->buildLifespanSnapshot($lifespanRow, [], $anchorTs, $evalTs);
            $avatars = $avatarsByChar[$charId] ?? [];
            $avatarUrl = $this->resolveAvatarUrlForTimestamp($row, $avatars, $anchorTs ?? ($currentTs > 0 ? $currentTs : null));
            $baseAttrs = $this->decodeJson($row->base_attributes ?? null, []);

            $items[] = [
                'id' => $charId,
                'user_sub' => (string) ($row->user_sub ?? ''),
                'world_id' => (string) ($row->world_id ?? $worldId),
                'name' => (string) ($row->name ?? '無名旅人'),
                'is_active' => (bool) ($row->is_active ?? false),
                'race' => $race,
                'gender' => $gender,
                'body_type' => $bodyType,
                'appearance_template' => (string) ($row->appearance_template ?: ($vis['appearance_template'] ?? 'ordinary')),
                'starting_location' => $startingLocation,
                'current_star_timestamp' => $currentTs,
                'current_star_label' => self::formatStarLabel($currentTs),
                'adult_height_cm' => isset($row->adult_height_cm) && (int) $row->adult_height_cm > 0 ? (int) $row->adult_height_cm : null,
                'adult_weight_kg' => isset($row->adult_weight_kg) && (int) $row->adult_weight_kg > 0 ? (int) $row->adult_weight_kg : null,
                'base_attributes' => $baseAttrs !== [] ? $baseAttrs : null,
                'lifespan' => $lifespan,
                'avatar_url' => $avatarUrl,
                'counts' => [
                    'wallets' => $walletCounts[$charId] ?? 0,
                    'held_items' => $heldItemCounts[$charId] ?? 0,
                ],
                'created_at' => $this->toIso8601($row->created_at ?? null),
                'updated_at' => $this->toIso8601($row->updated_at ?? null),
            ];
        }

        return [
            'meta' => [
                'world_id' => $worldId,
                'anchor' => $anchor,
                'characters' => $characters,
                'worlds' => $this->loadAvailableWorlds(),
                'counts' => [
                    'total' => count($items),
                    'sentient' => $npcCounts['sentient'],
                    'creature' => $npcCounts['creature'],
                    'characters' => count($rows),
                    'present' => 0,
                    'errand' => 0,
                    'departed' => 0,
                    'dead' => 0,
                ],
            ],
            'data' => $items,
        ];
    }

    /**
     * Single-source-of-truth Time-Slice inspector for a Player Character.
     *
     * @param  array{
     *     world_id?: ?string,
     *     as_of_star_timestamp?: ?int,
     *     sort_by?: string
     * }  $options
     * @return ?array<string, mixed>
     */
    public function inspectCharacter(string $characterId, array $options = []): ?array
    {
        if (! $this->hasTableCached('player_characters')) {
            return null;
        }

        $query = DB::table('player_characters')->where('id', $characterId);
        if (! empty($options['world_id'])) {
            $query->where('world_id', trim((string) $options['world_id']));
        }
        $row = $query->first();
        if ($row === null) {
            return null;
        }

        $worldId = (string) ($row->world_id ?: World::DEFAULT_WORLD_ID);
        $sortBy = ($options['sort_by'] ?? 'star_time') === 'created_at' ? 'created_at' : 'star_time';
        $anchorTs = isset($options['as_of_star_timestamp']) && $options['as_of_star_timestamp'] !== null
            ? (int) $options['as_of_star_timestamp']
            : null;

        $characters = $this->loadWorldCharacters($worldId);
        $anchor = $this->resolveAnchor($worldId, null, $anchorTs, $sortBy, $characters);

        $currentTs = (int) ($row->current_star_timestamp ?? 0);
        $startTimeArr = $this->decodeJson($row->starting_star_time ?? null, StarCalendar::defaultStartTime());
        $startTs = StarCalendar::toTimestamp(StarCalendar::normalize($startTimeArr));
        $evalTs = $anchorTs ?? ($currentTs > 0 ? $currentTs : $startTs);

        $charStatesByType = $this->loadEntityStatesForEntityByTypes($worldId, [
            WorldEntityState::ENTITY_ACTOR_TRAINING,
            WorldEntityState::ENTITY_ACTOR_EXTERNAL_BONUS,
            WorldEntityState::ENTITY_ACTOR_APPEARANCE_STATE,
        ], $characterId);
        $trainingStates = $charStatesByType[WorldEntityState::ENTITY_ACTOR_TRAINING] ?? [];
        $externalStates = $charStatesByType[WorldEntityState::ENTITY_ACTOR_EXTERNAL_BONUS] ?? [];
        $mutableAppearanceStates = $charStatesByType[WorldEntityState::ENTITY_ACTOR_APPEARANCE_STATE] ?? [];

        $avatars = $this->loadAvatars($worldId, $characterId, ActorAvatar::ACTOR_TYPE_CHARACTER);
        $npcNameMap = $this->loadNpcNameMap($worldId);
        $locationsById = $this->loadLocationNameMap($worldId);
        $charNameMap = [];
        foreach ($characters as $c) {
            $charNameMap[$c['id']] = $c['name'];
        }

        $vis = $this->decodeJson($row->visibility_profile ?? null, []);
        $card = $this->decodeJson($row->identity_card ?? null, []);
        $suspectedFields = $this->decodeJson($row->suspected_fields ?? null, []);
        $cardHistory = $this->decodeJson($row->card_history ?? null, []);

        $lifespanRow = (object) [
            'age_at_spawn' => isset($row->age) ? (int) $row->age : 20,
            'natural_lifespan_years' => isset($row->natural_lifespan_years) ? (int) $row->natural_lifespan_years : 100,
            'birth_star_timestamp' => $row->birth_star_timestamp ?? null,
            'expected_death_star_timestamp' => null,
            'death_star_timestamp' => null,
        ];
        $lifespan = $this->buildLifespanSnapshot($lifespanRow, [], $anchorTs, $evalTs);
        $physical = $this->buildPhysicalSnapshot($row, $mutableAppearanceStates, $lifespan, $anchorTs, $evalTs);
        $attributes = $this->buildAttributesSnapshot($row, $trainingStates, $externalStates, $anchorTs, $evalTs);

        // Wallets & Inventories
        $wallets = [];
        if ($this->hasTableCached('wallets')) {
            $currencies = $this->hasTableCached('currencies')
                ? Currency::query()->where('world_id', $worldId)->get()->keyBy('id')
                : collect();
            $walletRows = Wallet::query()
                ->where('world_id', $worldId)
                ->where('owner_type', Wallet::OWNER_CHARACTER)
                ->where('owner_id', $characterId)
                ->get();
            foreach ($walletRows as $w) {
                $curr = $currencies->get($w->currency_id);
                $wallets[] = $w->toContractArray($curr instanceof Currency ? $curr : null);
            }
        }

        $currentInventories = [];
        $heldIds = [];
        $templates = $this->hasTableCached('item_templates')
            ? ItemTemplate::query()->where('world_id', $worldId)->get()->keyBy('id')
            : collect();
        if ($this->hasTableCached('inventories')) {
            $invRows = InventoryItem::query()
                ->where('world_id', $worldId)
                ->where('owner_type', InventoryItem::OWNER_CHARACTER)
                ->where('owner_id', $characterId)
                ->orderBy('acquired_star_timestamp')
                ->get();
            foreach ($invRows as $inv) {
                $tpl = $inv->template_id !== null ? $templates->get($inv->template_id) : null;
                $acqTs = (int) ($inv->acquired_star_timestamp ?? 0);
                $currentInventories[] = [
                    'id' => (string) $inv->id,
                    'template_id' => $inv->template_id,
                    'canonical_name' => ($tpl instanceof ItemTemplate ? $tpl->canonical_name : null) ?: ($inv->custom_name ?: $inv->original_name ?: $inv->id),
                    'original_name' => $inv->original_name,
                    'custom_name' => $inv->custom_name,
                    'translations' => $inv->translations ?: ($tpl instanceof ItemTemplate ? $tpl->translations : []),
                    'category' => $inv->category ?: ($tpl instanceof ItemTemplate ? $tpl->category : 'misc'),
                    'quantity' => (int) $inv->quantity,
                    'item_status' => (string) $inv->item_status,
                    'condition_score' => $inv->condition_score !== null ? (int) $inv->condition_score : null,
                    'is_trackable' => (bool) $inv->is_trackable,
                    'acquired_star_timestamp' => $acqTs,
                    'acquired_star_label' => self::formatStarLabel($acqTs),
                    'updated_star_timestamp' => (int) ($inv->updated_star_timestamp ?? 0),
                    'terminated_star_timestamp' => $inv->terminated_star_timestamp !== null ? (int) $inv->terminated_star_timestamp : null,
                    'is_future' => $anchorTs !== null && $acqTs > $anchorTs,
                ];
                $heldIds[(string) $inv->id] = true;
            }
        }

        // Historical item provenance touching this character
        $allItemStates = $this->loadAllStatesByTypes($worldId, [WorldEntityState::ENTITY_ITEM])[WorldEntityState::ENTITY_ITEM] ?? [];
        $historicalGrouped = [];
        $itemEvents = [];
        if ($allItemStates !== []) {
            $touchedItemIds = $heldIds;
            foreach ($allItemStates as $st) {
                if ($this->payloadReferencesCharacter($st['state_payload'], $characterId)) {
                    $touchedItemIds[(string) $st['entity_id']] = true;
                }
            }
            if ($touchedItemIds !== []) {
                $invById = $this->hasTableCached('inventories')
                    ? InventoryItem::query()->whereIn('id', array_keys($touchedItemIds))->get()->keyBy('id')
                    : collect();
                foreach ($allItemStates as $st) {
                    $invId = (string) $st['entity_id'];
                    if (! isset($touchedItemIds[$invId])) {
                        continue;
                    }
                    $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
                    $isFuture = $anchorTs !== null && $effTs > $anchorTs;
                    $payload = $st['state_payload'];
                    $inv = $invById->get($invId);
                    $tpl = ($inv instanceof InventoryItem && $inv->template_id !== null) ? $templates->get($inv->template_id) : null;
                    $itemName = $inv instanceof InventoryItem
                        ? (($inv->custom_name ?: $inv->original_name) ?: ($tpl instanceof ItemTemplate ? $tpl->canonical_name : $invId))
                        : $invId;

                    $ev = [
                        'id' => $st['id'],
                        'inventory_id' => $invId,
                        'item_name' => $itemName,
                        'status' => $st['status'],
                        'summary_en' => $st['summary_en'],
                        'summary_original' => $st['summary_original'],
                        'from_owner' => $this->resolveOwnerPayload($payload['from_owner'] ?? null, $charNameMap, $npcNameMap, $locationsById),
                        'to_owner' => $this->resolveOwnerPayload($payload['to_owner'] ?? null, $charNameMap, $npcNameMap, $locationsById),
                        'effective_star_timestamp' => $effTs,
                        'effective_star_label' => self::formatStarLabel($effTs),
                        'created_at' => $st['created_at'],
                        'is_future' => $isFuture,
                    ];
                    $itemEvents[] = $ev;
                    if (! isset($historicalGrouped[$invId])) {
                        $historicalGrouped[$invId] = [
                            'inventory_id' => $invId,
                            'item_name' => $itemName,
                            'category' => $inv instanceof InventoryItem ? ($inv->category ?: 'misc') : 'misc',
                            'current_status' => $inv instanceof InventoryItem ? (string) $inv->item_status : 'unknown',
                            'currently_held' => isset($heldIds[$invId]),
                            'events' => [],
                        ];
                    }
                    $historicalGrouped[$invId]['events'][] = $ev;
                }
            }
        }

        // NPC Relationships toward this character
        $npcRelationships = [];
        if ($this->hasTableCached('npc_player_relationships')) {
            $hasTargetType = $this->hasColumnCached('npc_player_relationships', 'target_type');
            $relQuery = DB::table('npc_player_relationships')
                ->where('world_id', $worldId)
                ->where('target_character_id', $characterId);
            if ($hasTargetType) {
                $relQuery->where('target_type', 'character');
            }
            foreach ($relQuery->orderByDesc('updated_at')->get() as $rel) {
                $nid = (string) $rel->npc_id;
                $thoughts = $this->decodeJson($rel->recent_thoughts ?? null, []);
                $npcRelationships[] = [
                    'npc_id' => $nid,
                    'npc_name' => $npcNameMap[$nid] ?? $nid,
                    'acquaintance_status' => (string) ($rel->acquaintance_status ?? 'stranger'),
                    'affinity' => (int) ($rel->affinity ?? 0),
                    'trust' => (int) ($rel->trust ?? 0),
                    'evaluation_summary' => (string) ($rel->evaluation_summary ?? ''),
                    'impression_tags' => $this->decodeJson($rel->impression_tags ?? null, []),
                    'active_agenda' => $rel->short_term_agenda ?? ($rel->active_agenda ?? null),
                    'pending_hook' => $rel->pending_hook ?? null,
                    'pending_debt_amount' => isset($rel->pending_debt) ? (int) $rel->pending_debt : (isset($rel->pending_debt_amount) ? (int) $rel->pending_debt_amount : 0),
                    'pending_debt_currency_id' => $rel->pending_debt_currency_id ?? null,
                    'recent_thoughts' => $thoughts,
                    'updated_at' => $this->toIso8601($rel->updated_at ?? null),
                ];
            }
        }

        // NPC Knowledge about this character
        $npcKnowledge = [];
        if ($this->hasTableCached('npc_character_knowledge')) {
            $kRows = DB::table('npc_character_knowledge')
                ->where('world_id', $worldId)
                ->where('target_character_id', $characterId)
                ->orderBy('learned_star_timestamp')
                ->get();
            foreach ($kRows as $kr) {
                $nid = (string) $kr->npc_id;
                $ts = (int) ($kr->learned_star_timestamp ?? 0);
                $npcKnowledge[] = [
                    'id' => (string) $kr->id,
                    'npc_id' => $nid,
                    'npc_name' => $npcNameMap[$nid] ?? $nid,
                    'fact_key' => (string) ($kr->fact_category ?? ($kr->fact_key ?? '')),
                    'fact_value' => (string) ($kr->fact_content ?? ($kr->fact_value ?? '')),
                    'is_suspected' => (bool) ($kr->is_suspected ?? false),
                    'visibility' => (string) ($kr->visibility ?? 'character'),
                    'source' => (string) ($kr->source_type ?? ($kr->source ?? '')),
                    'learned_star_timestamp' => $ts,
                    'learned_star_label' => self::formatStarLabel($ts),
                    'created_at' => $this->toIso8601($kr->created_at ?? null),
                    'is_future' => $anchorTs !== null && $ts > $anchorTs,
                ];
            }
        }

        // Unified timeline events for this character
        $timelineEvents = [];
        foreach ($trainingStates as $st) {
            $ts = (int) ($st['effective_star_timestamp'] ?? 0);
            $timelineEvents[] = [
                'id' => 'train-'.$st['id'],
                'category' => 'training',
                'title' => '後天鍛鍊紀錄',
                'summary' => $st['summary_original'] ?: ($st['summary_en'] ?: '能力訓練調整'),
                'star_timestamp' => $ts,
                'star_label' => self::formatStarLabel($ts),
                'created_at' => $st['created_at'],
                'is_future' => $anchorTs !== null && $ts > $anchorTs,
                'is_active_at_anchor' => $anchorTs === null || $ts <= $anchorTs,
                'causal_character_id' => $characterId,
                'causal_character_name' => (string) ($row->name ?? ''),
                'payload' => $st['state_payload'],
            ];
        }
        foreach ($externalStates as $st) {
            $ts = (int) ($st['effective_star_timestamp'] ?? 0);
            $timelineEvents[] = [
                'id' => 'ext-'.$st['id'],
                'category' => 'external_bonus',
                'title' => '外部能力加成',
                'summary' => $st['summary_original'] ?: ($st['summary_en'] ?: '外部狀態／裝備加成'),
                'star_timestamp' => $ts,
                'star_label' => self::formatStarLabel($ts),
                'created_at' => $st['created_at'],
                'is_future' => $anchorTs !== null && $ts > $anchorTs,
                'is_active_at_anchor' => $anchorTs === null || $ts <= $anchorTs,
                'causal_character_id' => $characterId,
                'causal_character_name' => (string) ($row->name ?? ''),
                'payload' => $st['state_payload'],
            ];
        }
        foreach ($mutableAppearanceStates as $st) {
            $ts = (int) ($st['effective_star_timestamp'] ?? 0);
            $timelineEvents[] = [
                'id' => 'app-'.$st['id'],
                'category' => 'appearance',
                'title' => '外觀狀態變更',
                'summary' => $st['summary_original'] ?: ($st['summary_en'] ?: '可變外觀更新'),
                'star_timestamp' => $ts,
                'star_label' => self::formatStarLabel($ts),
                'created_at' => $st['created_at'],
                'is_future' => $anchorTs !== null && $ts > $anchorTs,
                'is_active_at_anchor' => $anchorTs === null || $ts <= $anchorTs,
                'causal_character_id' => $characterId,
                'causal_character_name' => (string) ($row->name ?? ''),
                'payload' => $st['state_payload'],
            ];
        }
        foreach ($avatars as $av) {
            $ts = (int) ($av->effective_star_timestamp ?? 0);
            $timelineEvents[] = [
                'id' => 'avatar-'.$av->id,
                'category' => 'avatar',
                'title' => '立繪生成 ('.($av->trigger_reason ?: 'initial').')',
                'summary' => (string) ($av->appearance_delta ?: '角色全身立繪更新'),
                'star_timestamp' => $ts,
                'star_label' => self::formatStarLabel($ts),
                'created_at' => $av->created_at?->toIso8601String(),
                'is_future' => $anchorTs !== null && $ts > $anchorTs,
                'is_active_at_anchor' => $anchorTs === null || $ts <= $anchorTs,
                'causal_character_id' => $characterId,
                'causal_character_name' => (string) ($row->name ?? ''),
                'payload' => ['image_url' => (string) $av->image_url],
            ];
        }
        foreach ($itemEvents as $ie) {
            $ts = (int) $ie['effective_star_timestamp'];
            $timelineEvents[] = [
                'id' => 'item-'.$ie['id'],
                'category' => 'item',
                'title' => '道具流向 · '.$ie['item_name'],
                'summary' => $ie['summary_original'] ?: ($ie['summary_en'] ?: $ie['status']),
                'star_timestamp' => $ts,
                'star_label' => self::formatStarLabel($ts),
                'created_at' => $ie['created_at'],
                'is_future' => $ie['is_future'],
                'is_active_at_anchor' => ! $ie['is_future'],
                'causal_character_id' => $characterId,
                'causal_character_name' => (string) ($row->name ?? ''),
                'payload' => ['inventory_id' => $ie['inventory_id'], 'status' => $ie['status']],
            ];
        }

        usort($timelineEvents, static function (array $a, array $b) use ($sortBy): int {
            if ($sortBy === 'created_at') {
                return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
            }

            return ((int) $b['star_timestamp']) <=> ((int) $a['star_timestamp']);
        });

        // Keyframes for scrubber
        $keyframes = [];
        if ($lifespan['birth_star_timestamp'] !== null) {
            $keyframes[] = [
                'kind' => 'birth',
                'label' => '出生',
                'star_timestamp' => (int) $lifespan['birth_star_timestamp'],
                'star_label' => (string) $lifespan['birth_star_label'],
                'is_future' => $anchorTs !== null && (int) $lifespan['birth_star_timestamp'] > $anchorTs,
            ];
        }
        $keyframes[] = [
            'kind' => 'spawn',
            'label' => '創角起始',
            'star_timestamp' => $startTs,
            'star_label' => self::formatStarLabel($startTs),
            'is_future' => $anchorTs !== null && $startTs > $anchorTs,
        ];
        if ($currentTs > 0 && $currentTs !== $startTs) {
            $keyframes[] = [
                'kind' => 'current',
                'label' => '角色當前進度',
                'star_timestamp' => $currentTs,
                'star_label' => self::formatStarLabel($currentTs),
                'is_future' => $anchorTs !== null && $currentTs > $anchorTs,
            ];
        }
        foreach ($timelineEvents as $ev) {
            $keyframes[] = [
                'kind' => $ev['category'],
                'label' => $ev['title'],
                'star_timestamp' => (int) $ev['star_timestamp'],
                'star_label' => (string) $ev['star_label'],
                'is_future' => (bool) $ev['is_future'],
            ];
        }
        if ($lifespan['expected_death_star_timestamp'] !== null) {
            $keyframes[] = [
                'kind' => 'expected_death',
                'label' => '預計壽終',
                'star_timestamp' => (int) $lifespan['expected_death_star_timestamp'],
                'star_label' => (string) $lifespan['expected_death_star_label'],
                'is_future' => $anchorTs !== null && (int) $lifespan['expected_death_star_timestamp'] > $anchorTs,
            ];
        }
        usort($keyframes, static fn (array $a, array $b): int => ((int) $a['star_timestamp']) <=> ((int) $b['star_timestamp']));

        return [
            'meta' => [
                'world_id' => $worldId,
                'anchor' => $anchor,
                'eval_star_timestamp' => $evalTs,
                'eval_star_label' => self::formatStarLabel($evalTs),
                'characters' => $characters,
                'worlds' => $this->loadAvailableWorlds(),
                'keyframes' => $keyframes,
            ],
            'snapshot' => [
                'identity' => [
                    'id' => $characterId,
                    'user_sub' => (string) ($row->user_sub ?? ''),
                    'world_id' => $worldId,
                    'name' => (string) ($row->name ?? '無名旅人'),
                    'is_active' => (bool) ($row->is_active ?? false),
                    'race' => (string) ($vis['race'] ?? '人類'),
                    'gender' => (string) ($vis['gender'] ?? '未指定'),
                    'body_type' => (string) ($vis['body_type'] ?? '一般體型'),
                    'appearance_template' => (string) ($row->appearance_template ?: ($vis['appearance_template'] ?? 'ordinary')),
                    'appearance_notes' => (string) ($vis['appearance_notes'] ?? '一般長相'),
                    'starting_location' => (string) ($row->starting_location ?? ''),
                    'pos_x' => isset($row->pos_x) ? (int) $row->pos_x : 0,
                    'pos_y' => isset($row->pos_y) ? (int) $row->pos_y : 0,
                    'pos_z' => isset($row->pos_z) ? (int) $row->pos_z : 0,
                    'travel_mode' => (string) ($row->travel_mode ?? 'walk'),
                    'starting_star_timestamp' => $startTs,
                    'starting_star_label' => self::formatStarLabel($startTs),
                    'current_star_timestamp' => $currentTs,
                    'current_star_label' => self::formatStarLabel($currentTs),
                    'appearance_seed_prompt' => (string) ($row->appearance_seed_prompt ?? ''),
                    'visual_seed' => isset($row->visual_seed) ? (int) $row->visual_seed : null,
                    'avatar_url' => $this->resolveAvatarUrlForTimestamp($row, $avatars, $anchorTs ?? ($currentTs > 0 ? $currentTs : null)),
                ],
                'lifespan' => $lifespan,
                'physical' => $physical,
                'attributes' => $attributes,
                'identity_card' => [
                    'visible_equipment' => is_array($vis['visible_equipment'] ?? null) ? $vis['visible_equipment'] : [],
                    'names' => is_array($card['names'] ?? null) ? $card['names'] : [],
                    'origins' => is_array($card['origins'] ?? null) ? $card['origins'] : [],
                    'titles' => is_array($card['titles'] ?? null) ? $card['titles'] : [],
                    'skills' => is_array($card['skills'] ?? null) ? $card['skills'] : [],
                    'passives' => is_array($card['passives'] ?? null) ? $card['passives'] : [],
                    'items' => is_array($card['items'] ?? null) ? $card['items'] : [],
                    'backstory' => (string) ($card['backstory'] ?? ''),
                    'suspected_fields' => $suspectedFields,
                    'card_history' => $cardHistory,
                ],
                'avatars' => $this->buildAvatarGallery($avatars, $anchorTs),
                'assets' => [
                    'wallets' => $wallets,
                    'current_inventories' => $currentInventories,
                    'historical_items' => array_values($historicalGrouped),
                ],
                'npc_relationships' => $npcRelationships,
                'npc_knowledge' => $npcKnowledge,
            ],
            'timeline_events' => $timelineEvents,
        ];
    }

    /**
     * Unfiltered Admin view of a single inventory item's complete provenance across world_entity_states.
     *
     * @param  array{world_id?: ?string, as_of_star_timestamp?: ?int, sort_by?: string}  $options
     * @return ?array<string, mixed>
     */
    public function inspectItem(string $inventoryId, array $options = []): ?array
    {
        if (! $this->hasTableCached('inventories')) {
            return null;
        }

        $query = InventoryItem::query()->where('id', $inventoryId);
        if (! empty($options['world_id'])) {
            $query->where('world_id', trim((string) $options['world_id']));
        }
        $item = $query->first();
        if ($item === null) {
            return null;
        }

        $worldId = (string) ($item->world_id ?: World::DEFAULT_WORLD_ID);
        $anchorTs = isset($options['as_of_star_timestamp']) && $options['as_of_star_timestamp'] !== null
            ? (int) $options['as_of_star_timestamp']
            : null;
        $sortBy = trim((string) ($options['sort_by'] ?? 'star_time')) === 'created_at' ? 'created_at' : 'star_time';

        $template = ($item->template_id !== null && $this->hasTableCached('item_templates'))
            ? ItemTemplate::query()->where('id', $item->template_id)->first()
            : null;

        $charNameMap = [];
        foreach ($this->loadWorldCharacters($worldId) as $c) {
            $charNameMap[$c['id']] = $c['name'];
        }
        $npcNameMap = $this->loadNpcNameMap($worldId);
        $locNameMap = $this->loadLocationNameMap($worldId);

        $states = $this->loadEntityStates($worldId, WorldEntityState::ENTITY_ITEM, $item->id);
        $events = [];
        foreach ($states as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            $payload = $st['state_payload'];
            $events[] = [
                'id' => $st['id'],
                'status' => $st['status'],
                'summary_en' => $st['summary_en'],
                'summary_original' => $st['summary_original'],
                'from_owner' => $this->resolveOwnerPayload($payload['from_owner'] ?? null, $charNameMap, $npcNameMap, $locNameMap),
                'to_owner' => $this->resolveOwnerPayload($payload['to_owner'] ?? null, $charNameMap, $npcNameMap, $locNameMap),
                'owner' => $this->resolveOwnerPayload($payload['owner'] ?? null, $charNameMap, $npcNameMap, $locNameMap),
                'location_id' => $payload['location_id'] ?? null,
                'location_name' => ! empty($payload['location_id'])
                    ? ($locNameMap[(string) $payload['location_id']] ?? ($payload['location_name'] ?? null))
                    : ($payload['location_name'] ?? null),
                'placement_state' => $payload['placement_state'] ?? null,
                'condition_score' => $payload['condition_score'] ?? null,
                'quantity' => $payload['quantity'] ?? null,
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'source_message_id' => $st['source_message_id'],
                'effective_star_timestamp' => $effTs,
                'effective_star_time' => StarCalendar::fromTimestamp($effTs),
                'effective_star_label' => self::formatStarLabel($effTs),
                'created_at' => $st['created_at'],
                'is_future' => $anchorTs !== null && $effTs > $anchorTs,
                'state_payload' => $payload,
            ];
        }

        usort($events, static function (array $a, array $b) use ($sortBy): int {
            if ($sortBy === 'created_at') {
                $cmp = strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''));
                if ($cmp !== 0) {
                    return $cmp;
                }
            }
            $tsCmp = $a['effective_star_timestamp'] <=> $b['effective_star_timestamp'];

            return $tsCmp !== 0 ? $tsCmp : strcmp((string) $a['id'], (string) $b['id']);
        });

        return [
            'meta' => [
                'world_id' => $worldId,
                'as_of_star_timestamp' => $anchorTs,
                'sort_by' => $sortBy,
            ],
            'item' => [
                'id' => (string) $item->id,
                'world_id' => $worldId,
                'template_id' => $item->template_id,
                'template_code' => $template?->code,
                'canonical_name' => $template?->canonical_name ?: ($item->custom_name ?: $item->original_name ?: $item->id),
                'original_name' => $item->original_name,
                'custom_name' => $item->custom_name,
                'translations' => $item->translations ?: ($template?->translations ?? []),
                'category' => $item->category ?: ($template?->category ?? 'misc'),
                'rarity_tier' => $template?->rarity_tier ?? 'common',
                'base_value' => $template?->base_value ?? 0,
                'quantity' => (int) $item->quantity,
                'item_status' => (string) $item->item_status,
                'condition_score' => $item->condition_score !== null ? (int) $item->condition_score : null,
                'is_trackable' => (bool) $item->is_trackable,
                'owner' => $this->resolveOwnerPayload([
                    'owner_type' => (string) $item->owner_type,
                    'owner_id' => (string) $item->owner_id,
                ], $charNameMap, $npcNameMap, $locNameMap),
                'placement_state' => $item->placement_state,
                'placement_note' => $item->placement_note,
                'instance_stats' => $item->instance_stats,
                'acquired_star_timestamp' => (int) ($item->acquired_star_timestamp ?? 0),
                'acquired_star_label' => self::formatStarLabel((int) ($item->acquired_star_timestamp ?? 0)),
                'updated_star_timestamp' => (int) ($item->updated_star_timestamp ?? 0),
                'dropped_at_star_timestamp' => $item->dropped_at_star_timestamp !== null ? (int) $item->dropped_at_star_timestamp : null,
                'terminated_star_timestamp' => $item->terminated_star_timestamp !== null ? (int) $item->terminated_star_timestamp : null,
            ],
            'provenance' => $events,
        ];
    }

    /**
     * Exact mirror of go-chat's ComputeEffectivePersonality:
     * signal = clampAffinity(affinity) * 0.6 + clampTrust(trust) * 0.4
     * mod = round(signal * 0.25) bounded in [-25, +25]
     * effective_altruism = clamp(altruism + mod), effective_integrity = clamp(integrity + mod),
     * effective_suspicion = clamp(suspicion - mod).
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    public static function computeEffectivePersonality(array $base, int $affinity, int $trust): array
    {
        $aff = max(-100, min(100, $affinity));
        $tr = max(-100, min(100, $trust));
        $signal = ($aff * 0.6) + ($tr * 0.4);
        $mod = (int) round($signal * 0.25);

        $clamp = static fn (int $v): int => max(0, min(100, $v));

        return [
            'affinity_mod' => $mod,
            'courage' => $clamp((int) ($base['courage'] ?? 50)),
            'suspicion' => $clamp((int) ($base['suspicion'] ?? 50) - $mod),
            'proactivity' => $clamp((int) ($base['proactivity'] ?? 50)),
            'altruism' => $clamp((int) ($base['altruism'] ?? 50) + $mod),
            'extroversion' => $clamp((int) ($base['extroversion'] ?? 50)),
            'directness' => $clamp((int) ($base['directness'] ?? 50)),
            'integrity' => $clamp((int) ($base['integrity'] ?? 60) + $mod),
        ];
    }

    public static function formatStarLabel(int $starTimestamp): string
    {
        $st = StarCalendar::fromTimestamp($starTimestamp);
        $year = (int) $st['year'];
        $yearText = match (true) {
            $year > 0 => '星歷 '.$year.' 年',
            $year === 0 => '星歷元年',
            default => '星歷前 '.abs($year).' 年',
        };

        return sprintf(
            '%s %d 月 %d 日 %02d:%02d',
            $yearText,
            (int) $st['month'],
            (int) $st['day'],
            (int) $st['hour'],
            (int) $st['minute'],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $characters
     * @return array<string, mixed>
     */
    private function resolveAnchor(
        string $worldId,
        ?string $asOfCharacterId,
        ?int $asOfStarTimestamp,
        string $sortBy,
        array $characters,
    ): array {
        $charId = $asOfCharacterId !== null && trim($asOfCharacterId) !== '' ? trim($asOfCharacterId) : null;
        $charObj = null;
        if ($charId !== null) {
            foreach ($characters as $c) {
                if ($c['id'] === $charId) {
                    $charObj = $c;
                    break;
                }
            }
        }

        $resolvedTs = $asOfStarTimestamp;
        $mode = 'omniscient';
        if ($charObj !== null) {
            $mode = 'character';
            if ($resolvedTs === null) {
                $resolvedTs = (int) $charObj['current_star_timestamp'];
            }
        } elseif ($resolvedTs !== null) {
            $mode = 'timestamp';
        }

        return [
            'mode' => $mode,
            'is_omniscient' => $resolvedTs === null,
            'world_id' => $worldId,
            'as_of_character_id' => $charObj !== null ? $charId : null,
            'as_of_character' => $charObj,
            'as_of_star_timestamp' => $resolvedTs,
            'as_of_star_time' => $resolvedTs !== null ? StarCalendar::fromTimestamp($resolvedTs) : null,
            'as_of_star_label' => $resolvedTs !== null ? self::formatStarLabel($resolvedTs) : '上帝全知總覽（T = ∞）',
            'sort_by' => $sortBy,
        ];
    }

    /**
     * Determine timestamp used for age/physical/mortality calculation when in omniscient mode (T = null).
     *
     * @param  list<array<string, mixed>>  $characters
     * @param  list<array<string, mixed>>  $events
     */
    private function resolveEvalTimestamp(?int $anchorTs, array $characters, array $events = []): int
    {
        if ($anchorTs !== null) {
            return $anchorTs;
        }

        $maxTs = StarCalendar::toTimestamp(StarCalendar::defaultStartTime());
        foreach ($characters as $c) {
            $ts = (int) ($c['current_star_timestamp'] ?? 0);
            if ($ts > $maxTs) {
                $maxTs = $ts;
            }
        }
        foreach ($events as $ev) {
            $ts = (int) ($ev['effective_star_timestamp'] ?? 0);
            if ($ts > $maxTs) {
                $maxTs = $ts;
            }
        }

        return $maxTs;
    }

    /**
     * @param  list<array<string, mixed>>  $npcStates
     * @return array<string, mixed>
     */
    private function buildLifespanSnapshot(object $row, array $npcStates, ?int $anchorTs, int $evalTs): array
    {
        $ageAtSpawn = isset($row->age_at_spawn) && (int) $row->age_at_spawn > 0 ? (int) $row->age_at_spawn : null;
        $lifespanYears = isset($row->natural_lifespan_years) && (int) $row->natural_lifespan_years > 0 ? (int) $row->natural_lifespan_years : 100;
        $birthTs = isset($row->birth_star_timestamp) && $row->birth_star_timestamp !== null ? (int) $row->birth_star_timestamp : null;
        $expectedDeathTs = isset($row->expected_death_star_timestamp) && $row->expected_death_star_timestamp !== null && (int) $row->expected_death_star_timestamp !== 0
            ? (int) $row->expected_death_star_timestamp
            : ($birthTs !== null ? $birthTs + ($lifespanYears * StarCalendar::MINUTES_PER_YEAR) : null);

        $deathTs = isset($row->death_star_timestamp) && $row->death_star_timestamp !== null && (int) $row->death_star_timestamp !== 0
            ? (int) $row->death_star_timestamp
            : null;

        $deathSummary = null;
        foreach ($npcStates as $st) {
            if (strtolower((string) $st['status']) === 'dead') {
                $stTs = (int) ($st['effective_star_timestamp'] ?? 0);
                if ($deathTs === null && $stTs > 0) {
                    $deathTs = $stTs;
                }
                if ($anchorTs === null || $stTs <= $anchorTs) {
                    $deathSummary = $st['summary_original'] ?: $st['summary_en'];
                }
            }
        }

        $adultAge = RaceAttributeCalculator::adultAge($lifespanYears);
        $ageAtAnchorExact = $ageAtSpawn !== null ? (float) $ageAtSpawn : 20.0;
        if ($birthTs !== null) {
            $ageAtAnchorExact = max(0.0, ($evalTs - $birthTs) / StarCalendar::MINUTES_PER_YEAR);
        }
        $ageAtAnchorYears = (int) floor($ageAtAnchorExact);
        $isAdult = $ageAtAnchorExact >= $adultAge;
        $growthProgressPct = (int) round(max(0.0, min(1.0, $ageAtAnchorExact / max(1, $adultAge))) * 100);

        $mortalityStatus = 'alive';
        if ($deathTs !== null && ($anchorTs === null || $deathTs <= $anchorTs)) {
            $mortalityStatus = 'story_death';
        } elseif ($expectedDeathTs !== null && $evalTs >= $expectedDeathTs) {
            $mortalityStatus = 'natural_death';
        }

        $remainingYears = 0.0;
        if ($mortalityStatus === 'alive' && $expectedDeathTs !== null) {
            $remainingYears = max(0.0, round(($expectedDeathTs - $evalTs) / StarCalendar::MINUTES_PER_YEAR, 2));
        }

        $lifespanProgressPct = (int) round(max(0.0, min(100.0, ($ageAtAnchorExact / max(1, $lifespanYears)) * 100)));

        return [
            'age_at_spawn' => $ageAtSpawn,
            'age_at_anchor' => round($ageAtAnchorExact, 2),
            'age_at_anchor_years' => $ageAtAnchorYears,
            'adult_age' => $adultAge,
            'is_adult' => $isAdult,
            'growth_stage' => $isAdult ? 'adult' : 'growing',
            'growth_progress_pct' => $growthProgressPct,
            'birth_star_timestamp' => $birthTs,
            'birth_star_time' => $birthTs !== null ? StarCalendar::fromTimestamp($birthTs) : null,
            'birth_star_label' => $birthTs !== null ? self::formatStarLabel($birthTs) : null,
            'natural_lifespan_years' => $lifespanYears,
            'expected_death_star_timestamp' => $expectedDeathTs,
            'expected_death_star_time' => $expectedDeathTs !== null ? StarCalendar::fromTimestamp($expectedDeathTs) : null,
            'expected_death_star_label' => $expectedDeathTs !== null ? self::formatStarLabel($expectedDeathTs) : null,
            'death_star_timestamp' => $deathTs,
            'death_star_time' => $deathTs !== null ? StarCalendar::fromTimestamp($deathTs) : null,
            'death_star_label' => $deathTs !== null ? self::formatStarLabel($deathTs) : null,
            'remaining_years' => $remainingYears,
            'lifespan_progress_pct' => $lifespanProgressPct,
            'mortality_status' => $mortalityStatus,
            'death_summary' => $deathSummary,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $identityStates
     * @return array<string, mixed>
     */
    private function projectIdentityAt(object $row, array $identityStates, ?int $anchorTs, ?string $asOfCharId): array
    {
        $baseName = (string) ($row->name ?? '');
        $baseCanonical = (string) ($row->canonical_name ?? '');
        $effectiveName = $baseName;
        $effectiveCanonical = $baseCanonical;
        $aliases = [];
        $isolatedReason = null;

        foreach ($identityStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            if ($anchorTs !== null && $effTs > $anchorTs) {
                continue;
            }
            $payload = $st['state_payload'];
            $witnesses = array_values(array_filter(array_map('strval', is_array($payload['witness_character_ids'] ?? null) ? $payload['witness_character_ids'] : [])));
            if ($asOfCharId !== null && $witnesses !== [] && ! in_array($asOfCharId, $witnesses, true)) {
                $candidateName = trim((string) ($payload['name'] ?? ''));
                if ($candidateName !== '') {
                    $isolatedReason = "角色尚未目擊或聽聞改名「{$candidateName}」（僅見原稱呼）";
                }
                continue;
            }

            if (! empty($payload['name'])) {
                $effectiveName = (string) $payload['name'];
            }
            if (! empty($payload['canonical_name'])) {
                $effectiveCanonical = (string) $payload['canonical_name'];
            }
            if (is_array($payload['aliases'] ?? null)) {
                foreach ($payload['aliases'] as $al) {
                    $s = trim((string) $al);
                    if ($s !== '' && ! in_array($s, $aliases, true)) {
                        $aliases[] = $s;
                    }
                }
            }
        }

        if ($baseName !== '' && ! in_array($baseName, $aliases, true)) {
            array_unshift($aliases, $baseName);
        }

        return [
            'effective_name' => $effectiveName,
            'effective_canonical_name' => $effectiveCanonical,
            'aliases' => $aliases,
            'isolated_reason' => $isolatedReason,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $appearanceStates
     */
    private function projectAppearanceSummaryAt(object $row, array $appearanceStates, ?int $anchorTs): string
    {
        $summary = (string) ($row->appearance_summary ?? '');
        foreach ($appearanceStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            if ($anchorTs !== null && $effTs > $anchorTs) {
                continue;
            }
            $payload = $st['state_payload'];
            $candidate = trim((string) ($payload['appearance_summary'] ?? ($payload['appearance_summary_en'] ?? '')));
            if ($candidate !== '') {
                $summary = $candidate;
            }
        }

        return $summary;
    }

    /**
     * @param  list<array<string, mixed>>  $npcStates
     * @param  array<string, string>  $locationsById
     * @param  array<string, mixed>  $lifespan
     * @return array<string, mixed>
     */
    private function projectPresenceAt(
        object $row,
        array $npcStates,
        array $locationsById,
        ?int $anchorTs,
        int $evalTs,
        array $lifespan,
    ): array {
        $locId = null;
        $locName = (string) ($row->home_location ?? '');
        $status = 'present';
        $companionCharId = null;
        $errandProgress = null;

        if ($lifespan['mortality_status'] !== 'alive') {
            $status = 'dead';
        }

        foreach ($npcStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            if ($anchorTs !== null && $effTs > $anchorTs) {
                continue;
            }
            $payload = $st['state_payload'];
            $stStatus = strtolower(trim((string) ($st['status'] ?? '')));
            $presStatus = strtolower(trim((string) ($payload['presence_status'] ?? '')));

            if ($presStatus === 'errand') {
                $tSplit = (int) ($payload['t_split'] ?? $effTs);
                $tArrive = (int) ($payload['t_arrive_errand'] ?? $tSplit);
                $tLeave = (int) ($payload['t_leave_errand'] ?? $tArrive);
                $tReunion = (int) ($payload['t_reunion'] ?? $tLeave);
                $tTimeout = (int) ($payload['t_timeout'] ?? ($tReunion > 0 ? $tReunion + self::DEFAULT_ERRAND_TIMEOUT_MINUTES : 0));
                $settled = (bool) ($payload['settled'] ?? false);
                $timeoutResolved = (bool) ($payload['timeout_resolved'] ?? false);

                if (! $settled && ! $timeoutResolved && $evalTs >= $tSplit) {
                    $errandLocId = (string) ($payload['errand_location_id'] ?? '');
                    $errandLocName = (string) ($payload['errand_location'] ?? ($locationsById[$errandLocId] ?? ''));
                    $reunionLocId = (string) ($payload['reunion_location_id'] ?? '');
                    $reunionLocName = (string) ($payload['reunion_location'] ?? ($locationsById[$reunionLocId] ?? ''));

                    $phase = match (true) {
                        $evalTs < $tArrive => 'traveling_to_errand',
                        $evalTs < $tLeave => 'at_errand',
                        $evalTs < $tReunion => 'returning_to_reunion',
                        $tTimeout > 0 && $evalTs < $tTimeout => 'waiting_reunion',
                        default => 'timed_out',
                    };

                    $totalSpan = max(1, $tReunion - $tSplit);
                    $progressPct = (int) round(max(0.0, min(100.0, (($evalTs - $tSplit) / $totalSpan) * 100)));

                    $errandProgress = [
                        'phase' => $phase,
                        'progress_pct' => $progressPct,
                        'owner_character_id' => $payload['owner_character_id'] ?? null,
                        'errand_type' => $payload['errand_type'] ?? 'repair',
                        'errand_location_id' => $errandLocId ?: null,
                        'errand_location_name' => $errandLocName ?: null,
                        'reunion_location_id' => $reunionLocId ?: null,
                        'reunion_location_name' => $reunionLocName ?: null,
                        'item_id' => $payload['item_id'] ?? null,
                        'item_name' => $payload['item_name'] ?? null,
                        'entrusted_amount' => isset($payload['entrusted_amount']) ? (int) $payload['entrusted_amount'] : 0,
                        'repair_cost' => isset($payload['repair_cost']) ? (int) $payload['repair_cost'] : 0,
                        'currency_id' => $payload['currency_id'] ?? null,
                        't_split' => $tSplit,
                        't_split_label' => self::formatStarLabel($tSplit),
                        't_arrive_errand' => $tArrive,
                        't_arrive_label' => self::formatStarLabel($tArrive),
                        't_leave_errand' => $tLeave,
                        't_leave_label' => self::formatStarLabel($tLeave),
                        't_reunion' => $tReunion,
                        't_reunion_label' => self::formatStarLabel($tReunion),
                        't_timeout' => $tTimeout,
                        't_timeout_label' => self::formatStarLabel($tTimeout),
                    ];

                    if ($phase === 'at_errand') {
                        $locId = $errandLocId ?: $locId;
                        $locName = $errandLocName ?: $locName;
                    } elseif ($phase === 'waiting_reunion') {
                        $locId = $reunionLocId ?: $locId;
                        $locName = $reunionLocName ?: $locName;
                    }

                    if ($lifespan['mortality_status'] === 'alive') {
                        $status = $phase === 'timed_out' ? 'departed' : 'errand';
                    }
                } elseif ($settled || $timeoutResolved) {
                    $errandProgress = null;
                }
            }

            if (! empty($payload['location_id'])) {
                $locId = (string) $payload['location_id'];
            }
            if (! empty($payload['location'])) {
                $locName = (string) $payload['location'];
            } elseif ($locId !== null && isset($locationsById[$locId])) {
                $locName = $locationsById[$locId];
            }
            if (array_key_exists('companion_character_id', $payload)) {
                $companionCharId = $payload['companion_character_id'] ? (string) $payload['companion_character_id'] : null;
            }

            if ($lifespan['mortality_status'] === 'alive' && $presStatus !== 'errand') {
                if ($stStatus === 'absent' || $presStatus === 'departed' || $presStatus === 'absent') {
                    $status = 'departed';
                } elseif ($stStatus === 'present' || $stStatus === 'active' || $stStatus === 'alive' || $stStatus === 'traveling') {
                    $status = $stStatus === 'traveling' ? 'traveling' : 'present';
                }
            }
        }

        if ($locName === '' && $locId !== null && isset($locationsById[$locId])) {
            $locName = $locationsById[$locId];
        }

        return [
            'status' => $status,
            'location_id' => $locId,
            'location_name' => $locName !== '' ? $locName : null,
            'companion_character_id' => $companionCharId,
            'errand_progress' => $errandProgress,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $mutableStates
     * @param  array<string, mixed>  $lifespan
     * @return array<string, mixed>
     */
    private function buildPhysicalSnapshot(
        object $row,
        array $mutableStates,
        array $lifespan,
        ?int $anchorTs,
        int $evalTs,
    ): array {
        $adultHeight = isset($row->adult_height_cm) && (int) $row->adult_height_cm > 0 ? (int) $row->adult_height_cm : null;
        $adultWeight = isset($row->adult_weight_kg) && (int) $row->adult_weight_kg > 0 ? (int) $row->adult_weight_kg : null;

        $effectiveHeight = $adultHeight;
        $effectiveWeight = $adultWeight;
        if ($adultHeight !== null && $adultWeight !== null && $lifespan['birth_star_timestamp'] !== null) {
            $scaled = RaceAttributeCalculator::effectivePhysicalAt(
                $adultHeight,
                $adultWeight,
                (int) $lifespan['birth_star_timestamp'],
                $evalTs,
                (int) $lifespan['natural_lifespan_years'],
            );
            $effectiveHeight = $scaled['height_cm'];
            $effectiveWeight = $scaled['weight_kg'];
        }

        $activeMutable = null;
        foreach ($mutableStates as $st) {
            if ($anchorTs !== null && (int) $st['effective_star_timestamp'] > $anchorTs) {
                continue;
            }
            $activeMutable = $st['state_payload'];
        }

        return [
            'adult_height_cm' => $adultHeight,
            'adult_weight_kg' => $adultWeight,
            'effective_height_cm' => $effectiveHeight,
            'effective_weight_kg' => $effectiveWeight,
            'appearance_profile' => $this->decodeJson($row->appearance_profile ?? null, []),
            'mutable_appearance_at_anchor' => $activeMutable,
            'mutable_appearance_history' => $this->tagTimelineStates($mutableStates, $anchorTs),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $trainingStates
     * @param  list<array<string, mixed>>  $externalStates
     * @return array<string, mixed>
     */
    private function buildAttributesSnapshot(
        object $row,
        array $trainingStates,
        array $externalStates,
        ?int $anchorTs,
        int $evalTs,
    ): array {
        $rawBase = $this->decodeJson($row->base_attributes ?? null, []);
        $keys = RaceAttributeCalculator::CORE_ATTRIBUTE_KEYS;

        $base = [];
        $rawTrainDelta = [];
        $extBonus = [];
        $activeExtLabels = [];
        $extHistory = [];

        foreach ($keys as $k) {
            $base[$k] = isset($rawBase[$k]) ? (int) $rawBase[$k] : 50;
            $rawTrainDelta[$k] = 0;
            $extBonus[$k] = 0;
        }

        foreach ($trainingStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            if ($anchorTs !== null && $effTs > $anchorTs) {
                continue;
            }
            $payload = $st['state_payload'];
            foreach ($keys as $k) {
                $rawTrainDelta[$k] += (int) ($payload[$k.'_delta'] ?? 0);
            }
        }

        foreach ($externalStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            $payload = $st['state_payload'];
            $isFuture = $anchorTs !== null && $effTs > $anchorTs;
            $endsAt = isset($payload['ends_at_star_timestamp']) ? (int) $payload['ends_at_star_timestamp'] : 0;
            $isPermanent = (bool) ($payload['is_permanent'] ?? false);
            $isExpired = ! $isPermanent && $endsAt > 0 && $endsAt <= $evalTs;

            $extHistory[] = [
                'id' => $st['id'],
                'source_label' => (string) ($payload['source_label'] ?? ($st['summary_original'] ?: $st['summary_en'])),
                'is_permanent' => $isPermanent,
                'effective_star_timestamp' => $effTs,
                'ends_at_star_timestamp' => $endsAt > 0 ? $endsAt : null,
                'is_future' => $isFuture,
                'is_expired' => $isExpired,
                'is_active' => ! $isFuture && ! $isExpired,
                'bonuses' => [
                    'strength' => (int) ($payload['strength_bonus'] ?? 0),
                    'constitution' => (int) ($payload['constitution_bonus'] ?? 0),
                    'agility' => (int) ($payload['agility_bonus'] ?? 0),
                    'magic' => (int) ($payload['magic_bonus'] ?? 0),
                ],
            ];

            if ($isFuture || $isExpired) {
                continue;
            }
            foreach ($keys as $k) {
                $extBonus[$k] += (int) ($payload[$k.'_bonus'] ?? 0);
            }
            $lbl = trim((string) ($payload['source_label'] ?? ''));
            if ($lbl !== '') {
                $activeExtLabels[] = $lbl;
            }
        }

        $stats = [];
        foreach ($keys as $k) {
            $b = $base[$k];
            $cap = (int) round($b * 0.20);
            $clampedTrain = max(-$cap, min($cap, $rawTrainDelta[$k]));
            $natural = max(1, min(RaceAttributeCalculator::NATURAL_ATTRIBUTE_MAX, $b + $clampedTrain));
            $effective = max(1, $natural + $extBonus[$k]);

            $stats[$k] = [
                'base' => $b,
                'training_delta' => $clampedTrain,
                'training_cap' => $cap,
                'natural' => $natural,
                'external_bonus' => $extBonus[$k],
                'effective' => $effective,
            ];
        }

        return [
            'has_explicit_base' => $rawBase !== [],
            'stats' => $stats,
            'active_external_labels' => $activeExtLabels,
            'external_bonuses' => $extHistory,
            'training_records' => $this->tagTimelineStates($trainingStates, $anchorTs),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cooldownStates
     * @return array<string, mixed>
     */
    private function buildMobilitySnapshot(object $row, array $cooldownStates, ?int $anchorTs, int $evalTs): array
    {
        $prof = $this->decodeJson($row->mobility_profile ?? null, []);
        $cooldownUntil = null;
        $isOnCooldown = false;

        foreach ($cooldownStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            if ($anchorTs !== null && $effTs > $anchorTs) {
                continue;
            }
            $payload = $st['state_payload'];
            $until = (int) ($payload['cooldown_until_star_timestamp'] ?? ($payload['ends_at_star_timestamp'] ?? 0));
            if ($until > 0 && ($cooldownUntil === null || $until > $cooldownUntil)) {
                $cooldownUntil = $until;
            }
        }
        if ($cooldownUntil !== null && $evalTs < $cooldownUntil) {
            $isOnCooldown = true;
        }

        return [
            'is_mountable' => (bool) ($prof['is_mountable'] ?? false),
            'can_fly' => (bool) ($prof['can_fly'] ?? false),
            'base_speed_m_per_min' => isset($prof['base_speed_m_per_min']) ? (int) $prof['base_speed_m_per_min'] : null,
            'sprint_multiplier' => isset($prof['sprint_multiplier']) ? (float) $prof['sprint_multiplier'] : null,
            'sprint_max_duration_minutes' => isset($prof['sprint_max_duration_minutes']) ? (int) $prof['sprint_max_duration_minutes'] : null,
            'sprint_cooldown_minutes' => isset($prof['sprint_cooldown_minutes']) ? (int) $prof['sprint_cooldown_minutes'] : null,
            'speed_variance_pct' => isset($prof['speed_variance_pct']) ? (int) $prof['speed_variance_pct'] : null,
            'active_cooldown_until_star_timestamp' => $cooldownUntil,
            'active_cooldown_until_label' => $cooldownUntil !== null ? self::formatStarLabel($cooldownUntil) : null,
            'is_on_cooldown_at_anchor' => $isOnCooldown,
            'cooldown_records' => $this->tagTimelineStates($cooldownStates, $anchorTs),
        ];
    }

    /**
     * @param  array<string, mixed>  $personality
     * @param  list<array<string, mixed>>  $npcRelationStates
     * @param  array<string, string>  $charNameMap
     * @param  array<string, string>  $npcNameMap
     * @return array{character_relationships: list<array<string, mixed>>, npc_relationships: list<array<string, mixed>>}
     */
    private function buildRelationshipsPanel(
        string $worldId,
        string $npcId,
        array $personality,
        array $npcRelationStates,
        array $charNameMap,
        array $npcNameMap,
        ?int $anchorTs,
    ): array {
        $charRels = [];
        $npcRelsByTarget = [];

        if ($this->hasTableCached('npc_player_relationships')) {
            $hasTargetType = $this->hasColumnCached('npc_player_relationships', 'target_type');
            $rows = NpcPlayerRelationship::query()
                ->where('world_id', $worldId)
                ->where('npc_id', $npcId)
                ->orderByDesc('last_interaction_star_timestamp')
                ->get();

            foreach ($rows as $rel) {
                $targetType = $hasTargetType ? (string) ($rel->target_type ?: 'character') : 'character';
                $targetId = (string) $rel->target_character_id;
                $lastTs = (int) ($rel->last_interaction_star_timestamp ?? 0);
                $isFuture = $anchorTs !== null && $lastTs > $anchorTs;
                $aff = NpcPlayerRelationship::clampAffinity((int) $rel->affinity);
                $tr = NpcPlayerRelationship::clampTrust((int) ($rel->trust ?? 0));

                $entry = [
                    'id' => (string) $rel->id,
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                    'target_name' => $targetType === 'npc'
                        ? ($npcNameMap[$targetId] ?? $targetId)
                        : ($charNameMap[$targetId] ?? $targetId),
                    'acquaintance_status' => (string) ($rel->acquaintance_status ?: 'stranger'),
                    'affinity' => $aff,
                    'trust' => $tr,
                    'effective_personality' => self::computeEffectivePersonality($personality, $aff, $tr),
                    'evaluation_summary' => (string) ($rel->evaluation_summary ?? ''),
                    'impression_tags' => is_array($rel->impression_tags) ? array_values($rel->impression_tags) : [],
                    'active_agenda' => (string) ($rel->short_term_agenda ?? ''),
                    'pending_hook' => (string) ($rel->pending_hook ?? ''),
                    'pending_debt' => (int) ($rel->pending_debt ?? 0),
                    'pending_debt_currency_id' => $rel->pending_debt_currency_id ?? null,
                    'recent_thoughts' => is_array($rel->recent_thoughts) ? array_values($rel->recent_thoughts) : [],
                    'last_interaction_star_timestamp' => $lastTs,
                    'last_interaction_star_label' => $lastTs > 0 ? self::formatStarLabel($lastTs) : null,
                    'is_future' => $isFuture,
                ];

                if ($targetType === 'npc') {
                    $npcRelsByTarget[$targetId] = $entry;
                } else {
                    $charRels[] = $entry;
                }
            }
        }

        // Overlay/append <= T and > T timeline records for NPC -> NPC relationships
        foreach ($npcRelationStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            $payload = $st['state_payload'];
            $targetNpcId = trim((string) ($payload['target_npc_id'] ?? ''));
            if ($targetNpcId === '') {
                continue;
            }
            $isFuture = $anchorTs !== null && $effTs > $anchorTs;
            $aff = NpcPlayerRelationship::clampAffinity((int) ($payload['affinity'] ?? 0));
            $tr = NpcPlayerRelationship::clampTrust((int) ($payload['trust'] ?? 0));

            if (! $isFuture) {
                $npcRelsByTarget[$targetNpcId] = [
                    'id' => $st['id'],
                    'target_type' => 'npc',
                    'target_id' => $targetNpcId,
                    'target_name' => $npcNameMap[$targetNpcId] ?? $targetNpcId,
                    'acquaintance_status' => (string) ($payload['acquaintance_status'] ?? 'acquainted'),
                    'affinity' => $aff,
                    'trust' => $tr,
                    'effective_personality' => self::computeEffectivePersonality($personality, $aff, $tr),
                    'evaluation_summary' => (string) ($payload['evaluation_summary'] ?? ''),
                    'impression_tags' => [],
                    'active_agenda' => '',
                    'pending_hook' => '',
                    'pending_debt' => 0,
                    'pending_debt_currency_id' => null,
                    'recent_thoughts' => [],
                    'last_interaction_star_timestamp' => $effTs,
                    'last_interaction_star_label' => self::formatStarLabel($effTs),
                    'is_future' => false,
                ];
            } elseif (! isset($npcRelsByTarget[$targetNpcId])) {
                $npcRelsByTarget[$targetNpcId] = [
                    'id' => $st['id'],
                    'target_type' => 'npc',
                    'target_id' => $targetNpcId,
                    'target_name' => $npcNameMap[$targetNpcId] ?? $targetNpcId,
                    'acquaintance_status' => (string) ($payload['acquaintance_status'] ?? 'acquainted'),
                    'affinity' => $aff,
                    'trust' => $tr,
                    'effective_personality' => self::computeEffectivePersonality($personality, $aff, $tr),
                    'evaluation_summary' => (string) ($payload['evaluation_summary'] ?? ''),
                    'impression_tags' => [],
                    'active_agenda' => '',
                    'pending_hook' => '',
                    'pending_debt' => 0,
                    'pending_debt_currency_id' => null,
                    'recent_thoughts' => [],
                    'last_interaction_star_timestamp' => $effTs,
                    'last_interaction_star_label' => self::formatStarLabel($effTs),
                    'is_future' => true,
                ];
            }
        }

        return [
            'character_relationships' => $charRels,
            'npc_relationships' => array_values($npcRelsByTarget),
        ];
    }

    /**
     * @param  array<string, string>  $charNameMap
     * @return list<array<string, mixed>>
     */
    private function buildKnowledgeList(
        string $worldId,
        string $npcId,
        array $charNameMap,
        ?int $anchorTs,
        string $sortBy,
    ): array {
        if (! $this->hasTableCached('npc_character_knowledge')) {
            return [];
        }

        $query = NpcCharacterKnowledge::query()
            ->where('world_id', $worldId)
            ->where('npc_id', $npcId);

        if ($sortBy === 'created_at') {
            $query->orderBy('created_at')->orderBy('id');
        } else {
            $query->orderBy('learned_star_timestamp')->orderBy('id');
        }

        $rows = $query->get();
        $out = [];
        foreach ($rows as $row) {
            $arr = $row->toContractArray();
            $ts = (int) $arr['learned_star_timestamp'];
            $isFuture = $anchorTs !== null && $ts > $anchorTs;
            $cid = (string) $arr['target_character_id'];
            $arr['target_character_name'] = $charNameMap[$cid] ?? $cid;
            $arr['learned_star_label'] = self::formatStarLabel($ts);
            $arr['created_at'] = $row->created_at?->toIso8601String();
            $arr['is_future'] = $isFuture;
            $arr['causal_status'] = $isFuture ? 'future_isolated' : 'active';
            $out[] = $arr;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $charNameMap
     * @return array<string, mixed>
     */
    private function buildDialoguesAndMemoriesPanel(
        string $worldId,
        string $npcId,
        array $charNameMap,
        ?int $anchorTs,
        string $sortBy,
        ?string $characterFilter,
    ): array {
        $dialogues = [];
        $charactersInteracted = [];

        if ($this->hasTableCached('chat_messages')) {
            $msgIdsFromParticipants = [];
            if ($this->hasTableCached('story_participants')) {
                $msgIdsFromParticipants = DB::table('story_participants')
                    ->where('world_id', $worldId)
                    ->where('entity_type', 'npc')
                    ->where('entity_id', $npcId)
                    ->orderByDesc('star_timestamp')
                    ->limit(250)
                    ->pluck('message_id')
                    ->all();
            }

            $hasWorldCol = $this->hasColumnCached('chat_messages', 'world_id');

            $directQuery = DB::table('chat_messages')
                ->where('sender_type', 'npc')
                ->where('sender_id', $npcId);
            if ($hasWorldCol) {
                $directQuery->where(function ($sub) use ($worldId): void {
                    $sub->where('world_id', $worldId)->orWhereNull('world_id');
                });
            }
            if ($sortBy === 'created_at') {
                $directQuery->orderBy('created_at')->orderBy('id');
            } else {
                $directQuery->orderBy('star_timestamp')->orderBy('id');
            }
            $rowsById = [];
            foreach ($directQuery->limit(250)->get() as $r) {
                $rowsById[(string) $r->id] = $r;
            }

            $missingIds = array_values(array_filter(
                $msgIdsFromParticipants,
                static fn ($mid): bool => ! isset($rowsById[(string) $mid]),
            ));
            if ($missingIds !== []) {
                $pQuery = DB::table('chat_messages')->whereIn('id', array_slice($missingIds, 0, 250));
                if ($hasWorldCol) {
                    $pQuery->where(function ($sub) use ($worldId): void {
                        $sub->where('world_id', $worldId)->orWhereNull('world_id');
                    });
                }
                foreach ($pQuery->get() as $r) {
                    $rowsById[(string) $r->id] = $r;
                }
            }

            $rows = array_values($rowsById);
            usort($rows, function (object $a, object $b) use ($sortBy): int {
                if ($sortBy === 'created_at') {
                    $cmp = strcmp((string) ($a->created_at ?? ''), (string) ($b->created_at ?? ''));
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                }
                $tsCmp = ((int) ($a->star_timestamp ?? 0)) <=> ((int) ($b->star_timestamp ?? 0));

                return $tsCmp !== 0 ? $tsCmp : strcmp((string) $a->id, (string) $b->id);
            });
            $rows = array_slice($rows, 0, 250);

            foreach ($rows as $r) {
                $cid = trim((string) ($r->character_id ?? ''));
                if ($cid !== '' && ! isset($charactersInteracted[$cid])) {
                    $charactersInteracted[$cid] = [
                        'character_id' => $cid,
                        'character_name' => $charNameMap[$cid] ?? $cid,
                    ];
                }
                if ($characterFilter !== null && $cid !== $characterFilter) {
                    continue;
                }

                $starTs = (int) ($r->star_timestamp ?? 0);
                $snapshot = $this->decodeJson($r->scene_snapshot ?? null, []);
                $internalThought = null;
                if (isset($snapshot['internal_thought']) && is_string($snapshot['internal_thought'])) {
                    $internalThought = $snapshot['internal_thought'];
                } elseif (isset($snapshot['internal_thoughts'][$npcId]) && is_string($snapshot['internal_thoughts'][$npcId])) {
                    $internalThought = $snapshot['internal_thoughts'][$npcId];
                }

                $dialogues[] = [
                    'id' => (string) $r->id,
                    'room_id' => (string) ($r->room_id ?? ''),
                    'character_id' => $cid !== '' ? $cid : null,
                    'character_name' => $cid !== '' ? ($charNameMap[$cid] ?? $cid) : null,
                    'sender_type' => (string) ($r->sender_type ?? ''),
                    'entry_type' => (string) ($r->entry_type ?? 'dialogue'),
                    'sender_id' => (string) ($r->sender_id ?? ''),
                    'sender_name' => (string) ($r->sender_name ?? ''),
                    'source_locale' => (string) ($r->source_locale ?? 'en'),
                    'original_content' => $r->original_content !== null ? (string) $r->original_content : null,
                    'content' => (string) ($r->content ?? ''),
                    'internal_thought' => $internalThought,
                    'star_timestamp' => $starTs,
                    'star_time' => StarCalendar::fromTimestamp($starTs),
                    'star_label' => self::formatStarLabel($starTs),
                    'created_at' => $this->toIso8601($r->created_at ?? null),
                    'is_future' => $anchorTs !== null && $starTs > $anchorTs,
                ];
            }
        }

        $memories = [];
        if ($this->hasTableCached('npc_memory_summaries')) {
            $mQuery = NpcMemorySummary::query()
                ->where('world_id', $worldId)
                ->where('npc_id', $npcId);
            if ($characterFilter !== null) {
                $mQuery->where('target_character_id', $characterFilter);
            }
            foreach ($mQuery->get() as $mRow) {
                $arr = $mRow->toInternalArray();
                $cid = (string) $arr['target_character_id'];
                if ($cid !== '' && ! isset($charactersInteracted[$cid])) {
                    $charactersInteracted[$cid] = [
                        'character_id' => $cid,
                        'character_name' => $charNameMap[$cid] ?? $cid,
                    ];
                }
                $arr['character_name'] = $charNameMap[$cid] ?? $cid;
                $sumTs = (int) ($arr['summarized_up_to_star_timestamp'] ?? 0);
                $arr['summarized_up_to_star_label'] = $sumTs > 0 ? self::formatStarLabel($sumTs) : null;
                $arr['is_future'] = $anchorTs !== null && $sumTs > $anchorTs;
                $memories[] = $arr;
            }
        }

        return [
            'characters_interacted' => array_values($charactersInteracted),
            'dialogues' => $dialogues,
            'memory_summaries' => $memories,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $npcStates
     * @param  list<array<string, mixed>>  $allItemStates
     * @param  array<string, string>  $charNameMap
     * @param  array<string, string>  $npcNameMap
     * @param  array<string, string>  $locationsById
     * @return array<string, mixed>
     */
    private function buildAssetsAndTrajectoryPanel(
        string $worldId,
        string $npcId,
        array $npcStates,
        array $allItemStates,
        array $charNameMap,
        array $npcNameMap,
        array $locationsById,
        ?int $anchorTs,
        string $sortBy,
    ): array {
        $wallets = [];
        if ($this->hasTableCached('wallets')) {
            $currencies = $this->hasTableCached('currencies')
                ? Currency::query()->where('world_id', $worldId)->get()->keyBy('id')
                : collect();
            $walletRows = Wallet::query()
                ->where('world_id', $worldId)
                ->where('owner_type', Wallet::OWNER_NPC)
                ->where('owner_id', $npcId)
                ->get();
            foreach ($walletRows as $w) {
                $curr = $currencies->get($w->currency_id);
                $wallets[] = $w->toContractArray($curr instanceof Currency ? $curr : null);
            }
        }

        $currentInventories = [];
        $heldIds = [];
        $templates = $this->hasTableCached('item_templates')
            ? ItemTemplate::query()->where('world_id', $worldId)->get()->keyBy('id')
            : collect();

        if ($this->hasTableCached('inventories')) {
            $invRows = InventoryItem::query()
                ->where('world_id', $worldId)
                ->where('owner_type', InventoryItem::OWNER_NPC)
                ->where('owner_id', $npcId)
                ->orderBy('acquired_star_timestamp')
                ->get();
            foreach ($invRows as $inv) {
                $tpl = $inv->template_id !== null ? $templates->get($inv->template_id) : null;
                $acqTs = (int) ($inv->acquired_star_timestamp ?? 0);
                $currentInventories[] = [
                    'id' => (string) $inv->id,
                    'template_id' => $inv->template_id,
                    'canonical_name' => ($tpl instanceof ItemTemplate ? $tpl->canonical_name : null) ?: ($inv->custom_name ?: $inv->original_name ?: $inv->id),
                    'original_name' => $inv->original_name,
                    'custom_name' => $inv->custom_name,
                    'translations' => $inv->translations ?: ($tpl instanceof ItemTemplate ? $tpl->translations : []),
                    'category' => $inv->category ?: ($tpl instanceof ItemTemplate ? $tpl->category : 'misc'),
                    'quantity' => (int) $inv->quantity,
                    'item_status' => (string) $inv->item_status,
                    'condition_score' => $inv->condition_score !== null ? (int) $inv->condition_score : null,
                    'is_trackable' => (bool) $inv->is_trackable,
                    'acquired_star_timestamp' => $acqTs,
                    'acquired_star_label' => self::formatStarLabel($acqTs),
                    'updated_star_timestamp' => (int) ($inv->updated_star_timestamp ?? 0),
                    'terminated_star_timestamp' => $inv->terminated_star_timestamp !== null ? (int) $inv->terminated_star_timestamp : null,
                    'is_future' => $anchorTs !== null && $acqTs > $anchorTs,
                ];
                $heldIds[(string) $inv->id] = true;
            }
        }

        // Historical Item Provenance: scan preloaded world_entity_states(entity_type='item') touching this NPC
        $itemEvents = [];
        $historicalGrouped = [];
        if ($allItemStates !== []) {
            $touchedItemIds = $heldIds;

            foreach ($allItemStates as $st) {
                $payload = $st['state_payload'];
                if ($this->payloadReferencesNpc($payload, $npcId)) {
                    $touchedItemIds[(string) $st['entity_id']] = true;
                }
            }

            if ($touchedItemIds !== []) {
                $invById = $this->hasTableCached('inventories')
                    ? InventoryItem::query()->whereIn('id', array_keys($touchedItemIds))->get()->keyBy('id')
                    : collect();

                foreach ($allItemStates as $st) {
                    $invId = (string) $st['entity_id'];
                    if (! isset($touchedItemIds[$invId])) {
                        continue;
                    }
                    $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
                    $isFuture = $anchorTs !== null && $effTs > $anchorTs;
                    $payload = $st['state_payload'];
                    $inv = $invById->get($invId);
                    $tpl = ($inv instanceof InventoryItem && $inv->template_id !== null) ? $templates->get($inv->template_id) : null;
                    $itemName = ($tpl instanceof ItemTemplate ? $tpl->canonical_name : null)
                        ?: ($inv instanceof InventoryItem ? ($inv->custom_name ?: $inv->original_name) : null)
                        ?: (string) ($payload['item_name'] ?? $invId);

                    $hop = [
                        'state_id' => $st['id'],
                        'inventory_id' => $invId,
                        'item_name' => $itemName,
                        'status' => $st['status'],
                        'summary' => $st['summary_original'] ?: $st['summary_en'],
                        'from_owner' => $this->resolveOwnerPayload($payload['from_owner'] ?? null, $charNameMap, $npcNameMap, $locationsById),
                        'to_owner' => $this->resolveOwnerPayload($payload['to_owner'] ?? null, $charNameMap, $npcNameMap, $locationsById),
                        'effective_star_timestamp' => $effTs,
                        'effective_star_label' => self::formatStarLabel($effTs),
                        'created_at' => $st['created_at'],
                        'is_future' => $isFuture,
                        'references_this_npc' => $this->payloadReferencesNpc($payload, $npcId),
                    ];
                    $itemEvents[] = $hop;

                    if (! isset($historicalGrouped[$invId])) {
                        $historicalGrouped[$invId] = [
                            'inventory_id' => $invId,
                            'item_name' => $itemName,
                            'category' => $inv instanceof InventoryItem ? ($inv->category ?: ($tpl instanceof ItemTemplate ? $tpl->category : 'misc')) : 'misc',
                            'current_owner' => $inv instanceof InventoryItem
                                ? $this->resolveOwnerPayload(['owner_type' => $inv->owner_type, 'owner_id' => $inv->owner_id], $charNameMap, $npcNameMap, $locationsById)
                                : null,
                            'current_status' => $inv instanceof InventoryItem ? (string) $inv->item_status : (string) $st['status'],
                            'condition_score' => $inv instanceof InventoryItem && $inv->condition_score !== null ? (int) $inv->condition_score : null,
                            'currently_held_by_npc' => $inv instanceof InventoryItem && $inv->owner_type === 'npc' && $inv->owner_id === $npcId,
                            'has_active_events_at_anchor' => false,
                            'only_future_events' => true,
                            'events' => [],
                        ];
                    }
                    if (! $isFuture) {
                        $historicalGrouped[$invId]['has_active_events_at_anchor'] = true;
                        $historicalGrouped[$invId]['only_future_events'] = false;
                    }
                    $historicalGrouped[$invId]['events'][] = $hop;
                }
            }
        }

        // Spatial & Errand trajectory
        $spatialTrajectory = [];
        foreach ($npcStates as $st) {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            $payload = $st['state_payload'];
            $locId = isset($payload['location_id']) ? (string) $payload['location_id'] : null;
            $locName = ! empty($payload['location'])
                ? (string) $payload['location']
                : ($locId !== null ? ($locationsById[$locId] ?? $locId) : null);

            $errand = null;
            if (strtolower((string) ($payload['presence_status'] ?? '')) === 'errand') {
                $errand = [
                    'errand_location' => $payload['errand_location'] ?? null,
                    'reunion_location' => $payload['reunion_location'] ?? null,
                    't_split' => $payload['t_split'] ?? null,
                    't_arrive_errand' => $payload['t_arrive_errand'] ?? null,
                    't_leave_errand' => $payload['t_leave_errand'] ?? null,
                    't_reunion' => $payload['t_reunion'] ?? null,
                    't_timeout' => $payload['t_timeout'] ?? null,
                    'settled' => (bool) ($payload['settled'] ?? false),
                    'timeout_resolved' => (bool) ($payload['timeout_resolved'] ?? false),
                ];
            }

            $spatialTrajectory[] = [
                'id' => $st['id'],
                'status' => $st['status'],
                'presence_status' => $payload['presence_status'] ?? null,
                'location_id' => $locId,
                'location_name' => $locName,
                'companion_character_id' => $payload['companion_character_id'] ?? null,
                'companion_character_name' => ! empty($payload['companion_character_id'])
                    ? ($charNameMap[(string) $payload['companion_character_id']] ?? (string) $payload['companion_character_id'])
                    : null,
                'errand' => $errand,
                'summary' => $st['summary_original'] ?: $st['summary_en'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'effective_star_timestamp' => $effTs,
                'effective_star_label' => self::formatStarLabel($effTs),
                'created_at' => $st['created_at'],
                'is_future' => $anchorTs !== null && $effTs > $anchorTs,
            ];
        }

        if ($sortBy === 'created_at') {
            usort($spatialTrajectory, static fn (array $a, array $b): int => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')) ?: ($a['effective_star_timestamp'] <=> $b['effective_star_timestamp']));
        }

        return [
            'wallets' => $wallets,
            'current_inventories' => $currentInventories,
            'historical_items' => array_values($historicalGrouped),
            'item_events' => $itemEvents,
            'spatial_trajectory' => $spatialTrajectory,
        ];
    }

    /**
     * @param  array<string, mixed>  $lifespan
     * @param  list<array<string, mixed>>  $npcStates
     * @param  list<array<string, mixed>>  $identityStates
     * @param  list<array<string, mixed>>  $appearanceStates
     * @param  list<array<string, mixed>>  $trainingStates
     * @param  list<array<string, mixed>>  $externalBonusStates
     * @param  list<array<string, mixed>>  $mutableAppearanceStates
     * @param  list<array<string, mixed>>  $cooldownStates
     * @param  list<array<string, mixed>>  $npcRelationStates
     * @param  list<ActorAvatar>  $avatars
     * @param  list<array<string, mixed>>  $knowledgeList
     * @param  list<array<string, mixed>>  $dialogues
     * @param  list<array<string, mixed>>  $itemEvents
     * @param  array<string, string>  $charNameMap
     * @param  array<string, string>  $npcNameMap
     * @param  array<string, string>  $locationsById
     * @return list<array<string, mixed>>
     */
    private function buildUnifiedTimelineEvents(
        object $row,
        array $lifespan,
        array $npcStates,
        array $identityStates,
        array $appearanceStates,
        array $trainingStates,
        array $externalBonusStates,
        array $mutableAppearanceStates,
        array $cooldownStates,
        array $npcRelationStates,
        array $avatars,
        array $knowledgeList,
        array $dialogues,
        array $itemEvents,
        array $charNameMap,
        array $npcNameMap,
        array $locationsById,
        ?int $anchorTs,
        string $sortBy,
    ): array {
        $events = [];
        $pushEvent = static function (array $ev) use (&$events, $anchorTs): void {
            $ts = (int) ($ev['star_timestamp'] ?? 0);
            $ev['star_time'] = StarCalendar::fromTimestamp($ts);
            $ev['star_label'] = self::formatStarLabel($ts);
            $ev['is_future'] = $anchorTs !== null && $ts > $anchorTs;
            $ev['causal_badge'] = $ev['is_future'] ? 'FUTURE_ISOLATED' : 'ACTIVE_AT_T';
            $events[] = $ev;
        };

        if ($lifespan['birth_star_timestamp'] !== null) {
            $pushEvent([
                'id' => 'lifecycle-birth-'.$row->id,
                'category' => 'lifecycle',
                'event_type' => 'birth',
                'title' => '出生紀年',
                'summary' => sprintf('%s 誕生（天生壽限 %d 年，成年定型 %d 歲）', (string) $row->name, (int) $lifespan['natural_lifespan_years'], (int) $lifespan['adult_age']),
                'status' => 'birth',
                'star_timestamp' => (int) $lifespan['birth_star_timestamp'],
                'created_at' => $this->toIso8601($row->created_at ?? null),
                'causal_character_id' => null,
                'causal_character_name' => null,
                'payload' => ['natural_lifespan_years' => $lifespan['natural_lifespan_years']],
            ]);
        }

        foreach ($npcStates as $st) {
            $payload = $st['state_payload'];
            $isErrand = strtolower((string) ($payload['presence_status'] ?? '')) === 'errand';
            $locId = $payload['location_id'] ?? null;
            $locName = $payload['location'] ?? ($locId ? ($locationsById[(string) $locId] ?? $locId) : null);
            $pushEvent([
                'id' => 'state-'.$st['id'],
                'category' => $isErrand ? 'errand' : 'presence',
                'event_type' => $isErrand ? 'errand_dispatch' : 'npc_state',
                'title' => $isErrand ? '分頭辦事出發' : ('狀態／位置變更：'.($st['status'] ?: 'updated')),
                'summary' => ($st['summary_original'] ?: $st['summary_en']) ?: ($locName ? "所在地：{$locName}" : '狀態更新'),
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $payload,
            ]);
        }

        foreach ($identityStates as $st) {
            $payload = $st['state_payload'];
            $witnesses = array_map(static fn ($cid): string => $charNameMap[(string) $cid] ?? (string) $cid, is_array($payload['witness_character_ids'] ?? null) ? $payload['witness_character_ids'] : []);
            $pushEvent([
                'id' => 'identity-'.$st['id'],
                'category' => 'identity',
                'event_type' => 'named',
                'title' => '取名／改名「'.($payload['name'] ?? '').'」',
                'summary' => ($st['summary_original'] ?: $st['summary_en']) ?: ('目擊者：'.($witnesses !== [] ? implode('、', $witnesses) : '無')),
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $payload,
            ]);
        }

        foreach ($appearanceStates as $st) {
            $pushEvent([
                'id' => 'appearance-'.$st['id'],
                'category' => 'appearance',
                'event_type' => 'appearance_changed',
                'title' => '外觀摘要變更',
                'summary' => $st['summary_original'] ?: $st['summary_en'],
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $st['state_payload'],
            ]);
        }

        foreach ($mutableAppearanceStates as $st) {
            $pushEvent([
                'id' => 'mutable-app-'.$st['id'],
                'category' => 'appearance',
                'event_type' => 'mutable_appearance',
                'title' => '髮型／傷疤／紋身特徵異動',
                'summary' => $st['summary_original'] ?: $st['summary_en'],
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $st['state_payload'],
            ]);
        }

        foreach ($trainingStates as $st) {
            $pushEvent([
                'id' => 'training-'.$st['id'],
                'category' => 'training',
                'event_type' => 'actor_training',
                'title' => '後天鍛鍊／能力異動',
                'summary' => $st['summary_original'] ?: $st['summary_en'],
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $st['state_payload'],
            ]);
        }

        foreach ($externalBonusStates as $st) {
            $pushEvent([
                'id' => 'ext-bonus-'.$st['id'],
                'category' => 'training',
                'event_type' => 'actor_external_bonus',
                'title' => '外部能力加成／銘文',
                'summary' => (string) ($st['state_payload']['source_label'] ?? ($st['summary_original'] ?: $st['summary_en'])),
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $st['state_payload'],
            ]);
        }

        foreach ($cooldownStates as $st) {
            $pushEvent([
                'id' => 'cooldown-'.$st['id'],
                'category' => 'cooldown',
                'event_type' => 'mount_cooldown',
                'title' => '坐騎／移動快衝冷卻',
                'summary' => $st['summary_original'] ?: $st['summary_en'],
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $st['state_payload'],
            ]);
        }

        foreach ($npcRelationStates as $st) {
            $payload = $st['state_payload'];
            $targetId = (string) ($payload['target_npc_id'] ?? '');
            $targetName = $npcNameMap[$targetId] ?? $targetId;
            $pushEvent([
                'id' => 'npc-rel-'.$st['id'],
                'category' => 'relation',
                'event_type' => 'npc_relation',
                'title' => "對 NPC「{$targetName}」主觀評價更新",
                'summary' => (string) ($payload['evaluation_summary'] ?? ($st['summary_original'] ?: $st['summary_en'])),
                'status' => $st['status'],
                'star_timestamp' => (int) $st['effective_star_timestamp'],
                'created_at' => $st['created_at'],
                'causal_character_id' => $st['causal_character_id'],
                'causal_character_name' => $st['causal_character_id'] ? ($charNameMap[$st['causal_character_id']] ?? $st['causal_character_id']) : null,
                'payload' => $payload,
            ]);
        }

        foreach ($avatars as $av) {
            $pushEvent([
                'id' => 'avatar-'.$av->id,
                'category' => 'avatar',
                'event_type' => 'avatar_generated',
                'title' => '全身立繪產生（'.($av->trigger_reason ?: 'initial').'）',
                'summary' => (string) ($av->appearance_delta ?: '初始外觀寫實立繪'),
                'status' => (string) ($av->trigger_reason ?: 'initial'),
                'star_timestamp' => (int) ($av->effective_star_timestamp ?? 0),
                'created_at' => $av->created_at?->toIso8601String(),
                'causal_character_id' => null,
                'causal_character_name' => null,
                'payload' => ['image_url' => (string) $av->image_url],
            ]);
        }

        foreach ($knowledgeList as $k) {
            $pushEvent([
                'id' => 'knowledge-'.$k['id'],
                'category' => 'knowledge',
                'event_type' => 'knowledge_learned',
                'title' => ($k['is_suspected'] ? '[疑似] ' : '').'認知寫入（'.$k['fact_category'].'）',
                'summary' => "{$k['target_character_name']}：{$k['fact_content']}（來源：{$k['source_actor_name']}）",
                'status' => $k['is_suspected'] ? 'suspected' : 'confirmed',
                'star_timestamp' => (int) $k['learned_star_timestamp'],
                'created_at' => $k['created_at'],
                'causal_character_id' => $k['target_character_id'],
                'causal_character_name' => $k['target_character_name'],
                'payload' => $k,
            ]);
        }

        foreach ($itemEvents as $ie) {
            $pushEvent([
                'id' => 'item-'.$ie['state_id'],
                'category' => 'item',
                'event_type' => 'item_'.$ie['status'],
                'title' => "道具流向：{$ie['item_name']}（{$ie['status']}）",
                'summary' => $ie['summary'] ?: "{$ie['item_name']} — {$ie['status']}",
                'status' => $ie['status'],
                'star_timestamp' => (int) $ie['effective_star_timestamp'],
                'created_at' => $ie['created_at'],
                'causal_character_id' => null,
                'causal_character_name' => null,
                'payload' => $ie,
            ]);
        }

        foreach ($dialogues as $d) {
            $excerpt = mb_substr((string) ($d['original_content'] ?: $d['content']), 0, 80);
            $pushEvent([
                'id' => 'msg-'.$d['id'],
                'category' => 'dialogue',
                'event_type' => $d['sender_type'].'_message',
                'title' => ($d['sender_name'] ?: $d['sender_type']).' 發言／演出',
                'summary' => $excerpt,
                'status' => $d['entry_type'],
                'star_timestamp' => (int) $d['star_timestamp'],
                'created_at' => $d['created_at'],
                'causal_character_id' => $d['character_id'],
                'causal_character_name' => $d['character_name'],
                'payload' => [
                    'message_id' => $d['id'],
                    'internal_thought' => $d['internal_thought'],
                ],
            ]);
        }

        if ($lifespan['expected_death_star_timestamp'] !== null) {
            $pushEvent([
                'id' => 'lifecycle-expected-death-'.$row->id,
                'category' => 'lifecycle',
                'event_type' => 'expected_death',
                'title' => '預計自然壽終',
                'summary' => sprintf('自然壽限 %d 年屆滿時刻', (int) $lifespan['natural_lifespan_years']),
                'status' => 'expected_death',
                'star_timestamp' => (int) $lifespan['expected_death_star_timestamp'],
                'created_at' => $this->toIso8601($row->created_at ?? null),
                'causal_character_id' => null,
                'causal_character_name' => null,
                'payload' => ['natural_lifespan_years' => $lifespan['natural_lifespan_years']],
            ]);
        }

        usort($events, static function (array $a, array $b) use ($sortBy): int {
            if ($sortBy === 'created_at') {
                $cmp = strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''));
                if ($cmp !== 0) {
                    return $cmp;
                }
            }
            $tsCmp = $a['star_timestamp'] <=> $b['star_timestamp'];

            return $tsCmp !== 0 ? $tsCmp : strcmp((string) $a['id'], (string) $b['id']);
        });

        return $events;
    }

    /**
     * Build compact horizontal Event Keyframe Scrubber points (excluding dense chat noise).
     *
     * @param  array<string, mixed>  $lifespan
     * @param  list<array<string, mixed>>  $timelineEvents
     * @return list<array<string, mixed>>
     */
    private function buildKeyframes(object $row, array $lifespan, array $timelineEvents, ?int $anchorTs): array
    {
        $keyframes = [];
        $seenKeys = [];

        foreach ($timelineEvents as $ev) {
            if ($ev['category'] === 'dialogue') {
                continue;
            }
            $dedup = $ev['event_type'].'|'.$ev['star_timestamp'];
            if (isset($seenKeys[$dedup])) {
                continue;
            }
            $seenKeys[$dedup] = true;
            $keyframes[] = [
                'id' => $ev['id'],
                'category' => $ev['category'],
                'event_type' => $ev['event_type'],
                'label' => $ev['title'],
                'summary' => $ev['summary'],
                'star_timestamp' => $ev['star_timestamp'],
                'star_label' => $ev['star_label'],
                'is_future' => $anchorTs !== null && $ev['star_timestamp'] > $anchorTs,
            ];

            // Expand errand sub-milestones into scrubber keyframes so developers can click each leg
            if ($ev['event_type'] === 'errand_dispatch' && is_array($ev['payload'] ?? null)) {
                $p = $ev['payload'];
                foreach ([
                    't_arrive_errand' => '抵達辦事地點：'.($p['errand_location'] ?? ''),
                    't_leave_errand' => '離開辦事地點：'.($p['errand_location'] ?? ''),
                    't_reunion' => '預計會合：'.($p['reunion_location'] ?? ''),
                ] as $field => $title) {
                    $subTs = isset($p[$field]) ? (int) $p[$field] : 0;
                    if ($subTs > 0) {
                        $keyframes[] = [
                            'id' => $ev['id'].'-'.$field,
                            'category' => 'errand',
                            'event_type' => $field,
                            'label' => $title,
                            'summary' => $title,
                            'star_timestamp' => $subTs,
                            'star_label' => self::formatStarLabel($subTs),
                            'is_future' => $anchorTs !== null && $subTs > $anchorTs,
                        ];
                    }
                }
            }
        }

        usort($keyframes, static fn (array $a, array $b): int => $a['star_timestamp'] <=> $b['star_timestamp']);

        return $keyframes;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadWorldCharacters(string $worldId): array
    {
        if (! $this->hasTableCached('player_characters')) {
            return [];
        }

        $rows = DB::table('player_characters')
            ->select([
                'id',
                'name',
                'user_sub',
                'starting_location',
                'current_star_time',
                'current_star_timestamp',
                'pos_x',
                'pos_y',
                'pos_z',
            ])
            ->where('world_id', $worldId)
            ->orderByDesc('updated_at')
            ->get();

        $out = [];
        foreach ($rows as $c) {
            $ts = (int) ($c->current_star_timestamp ?: 0);
            if ($ts === 0) {
                $starArr = $this->decodeJson($c->current_star_time ?? null, []);
                if ($starArr !== []) {
                    $ts = StarCalendar::toTimestamp(StarCalendar::normalize($starArr));
                }
            }
            $out[] = [
                'id' => (string) $c->id,
                'name' => (string) ($c->name ?: '無名旅人'),
                'user_sub' => (string) $c->user_sub,
                'starting_location' => (string) ($c->starting_location ?? ''),
                'current_star_timestamp' => $ts,
                'current_star_time' => StarCalendar::fromTimestamp($ts),
                'current_star_label' => self::formatStarLabel($ts),
                'pos_x' => (int) ($c->pos_x ?? 0),
                'pos_y' => (int) ($c->pos_y ?? 0),
                'pos_z' => (int) ($c->pos_z ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function loadAvailableWorlds(): array
    {
        if (! $this->hasTableCached('worlds')) {
            return [['id' => World::DEFAULT_WORLD_ID, 'name' => 'Taleweaving']];
        }

        return DB::table('worlds')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn (object $w): array => ['id' => (string) $w->id, 'name' => (string) $w->name])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function loadNpcNameMap(string $worldId): array
    {
        if (! $this->hasTableCached('npcs')) {
            return [];
        }

        return DB::table('npcs')
            ->where('world_id', $worldId)
            ->pluck('name', 'id')
            ->mapWithKeys(static fn ($name, $id): array => [(string) $id => (string) $name])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function loadLocationNameMap(string $worldId): array
    {
        if (! $this->hasTableCached('locations')) {
            return [];
        }

        return Location::query()
            ->where('world_id', $worldId)
            ->pluck('name', 'id')
            ->mapWithKeys(static fn ($name, $id): array => [(string) $id => (string) $name])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadEntityStates(string $worldId, string $entityType, string $entityId): array
    {
        if (! $this->hasTableCached('world_entity_states')) {
            return [];
        }

        return WorldEntityState::query()
            ->where('world_id', $worldId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get()
            ->map(fn (WorldEntityState $st): array => $this->serializeState($st))
            ->all();
    }

    /**
     * @param  list<string>  $entityTypes
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadEntityStatesForEntityByTypes(string $worldId, array $entityTypes, string $entityId): array
    {
        if ($entityTypes === [] || ! $this->hasTableCached('world_entity_states')) {
            return [];
        }

        $grouped = [];
        $rows = WorldEntityState::query()
            ->where('world_id', $worldId)
            ->whereIn('entity_type', $entityTypes)
            ->where('entity_id', $entityId)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get();

        foreach ($rows as $st) {
            $grouped[(string) $st->entity_type][] = $this->serializeState($st);
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $entityTypes
     * @param  list<string>  $entityIds
     * @return array<string, array<string, list<array<string, mixed>>>>
     */
    private function loadEntityStatesGroupedByTypes(string $worldId, array $entityTypes, array $entityIds): array
    {
        if ($entityTypes === [] || $entityIds === [] || ! $this->hasTableCached('world_entity_states')) {
            return [];
        }

        $grouped = [];
        $rows = WorldEntityState::query()
            ->where('world_id', $worldId)
            ->whereIn('entity_type', $entityTypes)
            ->whereIn('entity_id', $entityIds)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get();

        foreach ($rows as $st) {
            $grouped[(string) $st->entity_type][(string) $st->entity_id][] = $this->serializeState($st);
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $entityTypes
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadAllStatesByTypes(string $worldId, array $entityTypes): array
    {
        if ($entityTypes === [] || ! $this->hasTableCached('world_entity_states')) {
            return [];
        }

        $grouped = [];
        $rows = WorldEntityState::query()
            ->where('world_id', $worldId)
            ->whereIn('entity_type', $entityTypes)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get();

        foreach ($rows as $st) {
            $grouped[(string) $st->entity_type][] = $this->serializeState($st);
        }

        return $grouped;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeState(WorldEntityState $st): array
    {
        return [
            'id' => (string) $st->id,
            'entity_type' => (string) $st->entity_type,
            'entity_id' => (string) $st->entity_id,
            'status' => (string) $st->status,
            'prerequisite_status' => $st->prerequisite_status,
            'state_payload' => is_array($st->state_payload) ? $st->state_payload : [],
            'summary_en' => (string) ($st->summary_en ?? ''),
            'summary_original' => (string) ($st->summary_original ?? ''),
            'source_locale' => (string) ($st->source_locale ?? 'en'),
            'is_major_event' => (bool) $st->is_major_event,
            'effective_star_timestamp' => (int) ($st->effective_star_timestamp ?? 0),
            'causal_character_id' => $st->causal_character_id ? (string) $st->causal_character_id : null,
            'source_message_id' => $st->source_message_id ? (string) $st->source_message_id : null,
            'created_at' => $st->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<ActorAvatar>
     */
    private function loadAvatars(string $worldId, string $actorId, string $actorType = ActorAvatar::ACTOR_TYPE_NPC): array
    {
        if (! $this->hasTableCached('actor_avatars')) {
            return [];
        }

        return ActorAvatar::query()
            ->where('world_id', $worldId)
            ->where('actor_type', $actorType)
            ->where('actor_id', $actorId)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @param  list<string>  $actorIds
     * @return array<string, list<ActorAvatar>>
     */
    private function loadAvatarsGrouped(string $worldId, array $actorIds, string $actorType = ActorAvatar::ACTOR_TYPE_NPC): array
    {
        if ($actorIds === [] || ! $this->hasTableCached('actor_avatars')) {
            return [];
        }

        $grouped = [];
        $rows = ActorAvatar::query()
            ->where('world_id', $worldId)
            ->where('actor_type', $actorType)
            ->whereIn('actor_id', $actorIds)
            ->orderBy('effective_star_timestamp')
            ->orderBy('id')
            ->get();

        foreach ($rows as $av) {
            $grouped[(string) $av->actor_id][] = $av;
        }

        return $grouped;
    }

    /**
     * @param  list<ActorAvatar>  $avatars
     */
    private function resolveAvatarUrlForTimestamp(object $row, array $avatars, ?int $anchorTs): ?string
    {
        $url = ActorAvatar::resolveUrlAt($avatars, $anchorTs ?? -1);
        if ($url !== null) {
            return $url;
        }

        $fallback = trim((string) ($row->avatar_url ?? ''));

        return $fallback !== '' ? $fallback : null;
    }

    /**
     * @param  list<ActorAvatar>  $avatars
     * @return list<array<string, mixed>>
     */
    private function buildAvatarGallery(array $avatars, ?int $anchorTs): array
    {
        $activeUrl = ActorAvatar::resolveUrlAt($avatars, $anchorTs ?? -1);
        $activeMarked = false;
        $out = [];

        foreach ($avatars as $av) {
            $effTs = (int) ($av->effective_star_timestamp ?? 0);
            $isFuture = $anchorTs !== null && $effTs > $anchorTs;
            $out[] = [
                'id' => (string) $av->id,
                'image_url' => (string) $av->image_url,
                'visual_prompt' => (string) ($av->visual_prompt ?? ''),
                'appearance_delta' => $av->appearance_delta,
                'trigger_reason' => (string) ($av->trigger_reason ?? 'initial'),
                'effective_star_timestamp' => $effTs,
                'effective_star_label' => self::formatStarLabel($effTs),
                'source_message_id' => $av->source_message_id,
                'created_at' => $av->created_at?->toIso8601String(),
                'is_future' => $isFuture,
                'is_active_at_anchor' => false,
            ];
        }

        for ($i = count($out) - 1; $i >= 0; $i--) {
            if (! $out[$i]['is_future'] && $activeUrl !== null && $out[$i]['image_url'] === $activeUrl && ! $activeMarked) {
                $out[$i]['is_active_at_anchor'] = true;
                $activeMarked = true;
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $states
     * @return list<array<string, mixed>>
     */
    private function tagTimelineStates(array $states, ?int $anchorTs, ?string $asOfCharId = null): array
    {
        return array_map(static function (array $st) use ($anchorTs, $asOfCharId): array {
            $effTs = (int) ($st['effective_star_timestamp'] ?? 0);
            $st['effective_star_label'] = self::formatStarLabel($effTs);
            $st['is_future'] = $anchorTs !== null && $effTs > $anchorTs;
            $witnesses = $st['state_payload']['witness_character_ids'] ?? null;
            if ($asOfCharId !== null && is_array($witnesses)) {
                $st['is_witnessed_by_anchor_char'] = $witnesses === [] || in_array($asOfCharId, array_map('strval', $witnesses), true);
            }

            return $st;
        }, $states);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizePersonality(array $raw, string $rpgClass): array
    {
        $courage = (int) ($raw['courage'] ?? 50);
        $suspicion = (int) ($raw['suspicion'] ?? ($raw['suspicion_level'] ?? 50));
        $proactivity = (int) ($raw['proactivity'] ?? ($raw['curiosity'] ?? 50));
        $altruism = (int) ($raw['altruism'] ?? ($raw['warmth'] ?? 50));
        $extroversion = (int) ($raw['extroversion'] ?? 50);
        $directness = (int) ($raw['directness'] ?? 50);
        $hasIntegrity = array_key_exists('integrity', $raw);
        $integrity = $hasIntegrity ? (int) $raw['integrity'] : 60;

        $clamp = static fn (int $v): int => max(0, min(100, $v));

        return [
            'courage' => $clamp($courage),
            'suspicion' => $clamp($suspicion),
            'proactivity' => $clamp($proactivity),
            'altruism' => $clamp($altruism),
            'extroversion' => $clamp($extroversion),
            'directness' => $clamp($directness),
            'integrity' => $clamp($integrity),
            'has_integrity' => $hasIntegrity,
            'rpg_class' => $rpgClass,
            'traits' => is_array($raw['traits'] ?? null) ? array_values($raw['traits']) : [],
        ];
    }

    private function normalizeEntityKind(?string $raw): string
    {
        return strtolower(trim((string) $raw)) === 'creature' ? 'creature' : 'sentient';
    }

    private function classifyFilterStatus(string $presenceStatus, string $mortalityStatus): string
    {
        if ($mortalityStatus !== 'alive' || $presenceStatus === 'dead') {
            return 'dead';
        }
        if ($presenceStatus === 'errand') {
            return 'errand';
        }
        if ($presenceStatus === 'departed' || $presenceStatus === 'absent') {
            return 'departed';
        }

        return 'present';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadReferencesNpc(array $payload, string $npcId): bool
    {
        foreach (['from_owner', 'to_owner', 'owner'] as $key) {
            if (is_array($payload[$key] ?? null)
                && ($payload[$key]['owner_type'] ?? '') === 'npc'
                && ($payload[$key]['owner_id'] ?? '') === $npcId) {
                return true;
            }
        }
        foreach (['actor_id', 'thief_npc_id', 'npc_id'] as $idKey) {
            if (($payload[$idKey] ?? '') === $npcId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadReferencesCharacter(array $payload, string $characterId): bool
    {
        foreach (['from_owner', 'to_owner', 'owner'] as $key) {
            if (is_array($payload[$key] ?? null)
                && ($payload[$key]['owner_type'] ?? '') === 'character'
                && ($payload[$key]['owner_id'] ?? '') === $characterId) {
                return true;
            }
        }
        foreach (['actor_id', 'character_id'] as $idKey) {
            if (($payload[$idKey] ?? '') === $characterId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $charNameMap
     * @param  array<string, string>  $npcNameMap
     * @param  array<string, string>  $locNameMap
     * @return ?array<string, mixed>
     */
    private function resolveOwnerPayload(mixed $owner, array $charNameMap, array $npcNameMap, array $locNameMap): ?array
    {
        if (! is_array($owner)) {
            return null;
        }
        $type = (string) ($owner['owner_type'] ?? '');
        $id = (string) ($owner['owner_id'] ?? '');
        if ($type === '' && $id === '') {
            return null;
        }
        $label = match ($type) {
            'character' => $charNameMap[$id] ?? $id,
            'npc' => $npcNameMap[$id] ?? $id,
            'location' => $locNameMap[$id] ?? $id,
            default => $id,
        };

        return [
            'owner_type' => $type,
            'owner_id' => $id,
            'label' => $label,
        ];
    }

    /**
     * @param  list<string>  $npcIds
     * @return array<string, int>
     */
    private function countByNpc(string $table, string $worldId, array $npcIds): array
    {
        if ($npcIds === [] || ! $this->hasTableCached($table)) {
            return [];
        }

        return DB::table($table)
            ->selectRaw('npc_id, COUNT(*) as cnt')
            ->where('world_id', $worldId)
            ->whereIn('npc_id', $npcIds)
            ->groupBy('npc_id')
            ->pluck('cnt', 'npc_id')
            ->mapWithKeys(static fn ($c, $id): array => [(string) $id => (int) $c])
            ->all();
    }

    /**
     * @param  list<string>  $ownerIds
     * @return array<string, int>
     */
    private function countOwnerRows(string $table, string $worldId, string $ownerType, array $ownerIds): array
    {
        if ($ownerIds === [] || ! $this->hasTableCached($table)) {
            return [];
        }

        return DB::table($table)
            ->selectRaw('owner_id, COUNT(*) as cnt')
            ->where('world_id', $worldId)
            ->where('owner_type', $ownerType)
            ->whereIn('owner_id', $ownerIds)
            ->groupBy('owner_id')
            ->pluck('cnt', 'owner_id')
            ->mapWithKeys(static fn ($c, $id): array => [(string) $id => (int) $c])
            ->all();
    }

    /**
     * @param  list<string>  $npcIds
     * @return array<string, int>
     */
    private function countNpcMessages(array $npcIds): array
    {
        if ($npcIds === [] || ! $this->hasTableCached('chat_messages')) {
            return [];
        }

        return DB::table('chat_messages')
            ->selectRaw('sender_id, COUNT(*) as cnt')
            ->where('sender_type', 'npc')
            ->whereIn('sender_id', $npcIds)
            ->groupBy('sender_id')
            ->pluck('cnt', 'sender_id')
            ->mapWithKeys(static fn ($c, $id): array => [(string) $id => (int) $c])
            ->all();
    }

    private function hasTableCached(string $table): bool
    {
        if (app()->runningUnitTests()) {
            return Schema::hasTable($table);
        }

        $conn = DB::getDefaultConnection();
        $key = $conn.':'.$table;
        if (! array_key_exists($key, self::$tableExistsCache)) {
            self::$tableExistsCache[$key] = Schema::hasTable($table);
        }

        return self::$tableExistsCache[$key];
    }

    private function hasColumnCached(string $table, string $column): bool
    {
        if (app()->runningUnitTests()) {
            return Schema::hasColumn($table, $column);
        }

        $conn = DB::getDefaultConnection();
        $key = $conn.':'.$table.'.'.$column;
        if (! array_key_exists($key, self::$columnExistsCache)) {
            self::$columnExistsCache[$key] = Schema::hasColumn($table, $column);
        }

        return self::$columnExistsCache[$key];
    }

    /**
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $raw, array $default = []): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || trim($raw) === '') {
            return $default;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : $default;
    }

    private function toIso8601(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return is_string($value) ? $value : null;
        }
    }
}
