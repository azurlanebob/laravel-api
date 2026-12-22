<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Services;

use App\Modules\Economy\Services\EconomyService;
use App\Modules\PlayerIdentity\Models\Calendar;
use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Modules\PlayerIdentity\Models\Region;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use App\Modules\World\Services\WorldPackService;
use App\Support\Tracing\OtlpTracer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PlayerCharacterService
{
    public const string DEFAULT_NAME = '無名旅人';

    public const string DEFAULT_CHARACTER_NAME = self::DEFAULT_NAME;

    /**
     * Whitelisted first-glance appearance templates for character creation.
     *
     * @var array<string, string>
     */
    public const array APPEARANCE_TEMPLATES = [
        'ordinary' => '一般長相',
        'travel_worn' => '風塵僕僕的旅裝，神色平靜',
        'noble_refined' => '衣著整潔考究、舉止帶著微光般的貴氣',
        'mysterious_hooded' => '身披深色兜帽斗篷，神態低調難測',
        'rugged_mercenary' => '眉宇間帶著歷練風霜的粗獷輪廓',
        'traveler' => '風塵僕僕的旅裝，神色平靜',
        'rugged' => '神色沉穩、略帶風霜的冒險者氣息',
        'elegant' => '衣著整潔得體，舉止從容',
    ];

    /** @var list<string> */
    public const array RACE_WHITELIST = ['人類', '精靈', '半精靈', '矮人', '獸人', '龍裔', '星詠混血'];

    /** @var list<string> */
    public const array GENDER_WHITELIST = ['未指定', '男性', '女性', '中性'];

    /** @var list<string> */
    public const array BODY_TYPE_WHITELIST = ['一般體型', '纖細', '勻稱', '高大結實', '嬌小靈巧', '壯碩', '修長'];

    /** @var list<string> */
    public const array VISIBLE_EQUIPMENT_WHITELIST = [
        '木製旅杖',
        '麻布行囊',
        '防風銅提燈',
        '略微生鏽的鐵錘',
        '刻有聖徽的舊斗篷',
        '舊草藥皮囊',
    ];

    public function __construct(
        private readonly OtlpTracer $tracer,
        private readonly ?WorldPackService $worldPacks = null,
        private readonly ?EconomyService $economy = null,
    ) {}

    /**
     * Resolve whitelists and starter policy for a given world_id (with safe defaults).
     *
     * @return array{
     *     world_id: string,
     *     default_actor_label: string,
     *     default_origin_label: string,
     *     default_age: int,
     *     default_start_time: array{year: int, month: int, day: int, hour: int, minute: int},
     *     default_appearance_template: string,
     *     default_appearance_notes: string,
     *     races: list<string>,
     *     genders: list<string>,
     *     body_types: list<string>,
     *     appearance_templates: array<string, string>,
     *     visible_equipment: list<string>
     * }
     */
    public function resolveCreationPolicy(string $worldId = World::DEFAULT_WORLD_ID): array
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        $pack = $this->worldPacks?->getInternalWorldPack($cleanWorldId);

        $races = self::RACE_WHITELIST;
        $genders = self::GENDER_WHITELIST;
        $bodyTypes = self::BODY_TYPE_WHITELIST;
        $templates = self::APPEARANCE_TEMPLATES;
        $equipment = self::VISIBLE_EQUIPMENT_WHITELIST;
        $actorLabel = self::DEFAULT_NAME;
        $originLabel = '旅人';
        $defaultAge = 20;
        $defaultStartTime = StarCalendar::defaultStartTime();
        $defaultTpl = 'ordinary';
        $defaultNotes = '一般長相';

        if (is_array($pack)) {
            $actorLabel = trim((string) ($pack['default_actor_label'] ?? $actorLabel)) ?: $actorLabel;
            $originLabel = trim((string) ($pack['default_origin_label'] ?? $originLabel)) ?: $originLabel;

            if (isset($pack['races']) && is_array($pack['races']) && $pack['races'] !== []) {
                $extracted = $this->extractLabelsOrKeys($pack['races']);
                if ($extracted !== []) {
                    $races = $extracted;
                }
            }

            $policy = is_array($pack['starting_character_policy'] ?? null) ? $pack['starting_character_policy'] : [];
            if (isset($policy['default_age']) && (int) $policy['default_age'] > 0) {
                $defaultAge = (int) $policy['default_age'];
            }
            if (isset($policy['default_appearance_template']) && trim((string) $policy['default_appearance_template']) !== '') {
                $defaultTpl = trim((string) $policy['default_appearance_template']);
            }
            if (isset($policy['default_appearance_notes']) && trim((string) $policy['default_appearance_notes']) !== '') {
                $defaultNotes = trim((string) $policy['default_appearance_notes']);
            }
            if (isset($policy['genders']) && is_array($policy['genders']) && $policy['genders'] !== []) {
                $extracted = $this->extractLabelsOrKeys($policy['genders']);
                if ($extracted !== []) {
                    $genders = $extracted;
                }
            }
            if (isset($policy['body_types']) && is_array($policy['body_types']) && $policy['body_types'] !== []) {
                $extracted = $this->extractLabelsOrKeys($policy['body_types']);
                if ($extracted !== []) {
                    $bodyTypes = $extracted;
                }
            }
            if (isset($policy['appearance_templates']) && is_array($policy['appearance_templates']) && $policy['appearance_templates'] !== []) {
                $tplMap = [];
                foreach ($policy['appearance_templates'] as $item) {
                    if (is_array($item) && ! empty($item['key'])) {
                        $k = (string) $item['key'];
                        $tplMap[$k] = (string) ($item['label'] ?? $k);
                    }
                }
                if ($tplMap !== []) {
                    $templates = $tplMap;
                    if (! array_key_exists($defaultTpl, $templates)) {
                        $defaultTpl = (string) array_key_first($templates);
                    }
                    $defaultNotes = $templates[$defaultTpl];
                }
            }
            if (isset($policy['visible_equipment_whitelist']) && is_array($policy['visible_equipment_whitelist'])) {
                $extracted = $this->extractLabelsOrKeys($policy['visible_equipment_whitelist']);
                $equipment = $extracted;
            }

            $calCfg = is_array($pack['calendar_config'] ?? null) ? $pack['calendar_config'] : [];
            if (isset($calCfg['default_start_time']) && is_array($calCfg['default_start_time'])) {
                $defaultStartTime = StarCalendar::normalize($calCfg['default_start_time']);
            }
        }

        return [
            'world_id' => $cleanWorldId,
            'default_actor_label' => $actorLabel,
            'default_origin_label' => $originLabel,
            'default_age' => $defaultAge,
            'default_start_time' => $defaultStartTime,
            'default_appearance_template' => $defaultTpl,
            'default_appearance_notes' => $defaultNotes,
            'default_currency_id' => trim((string) ($policy['default_currency_id'] ?? 'orion_standard')),
            'default_starting_balance' => max(0, (int) ($policy['default_starting_balance'] ?? 50)),
            'races' => $races,
            'genders' => $genders,
            'body_types' => $bodyTypes,
            'appearance_templates' => $templates,
            'visible_equipment' => $equipment,
        ];
    }

    public function worldExistsAndActive(string $worldId): bool
    {
        $clean = trim($worldId);
        if ($clean === '') {
            return true;
        }
        if ($this->worldPacks !== null) {
            return $this->worldPacks->findActiveWorld($clean) !== null;
        }

        return $clean === World::DEFAULT_WORLD_ID;
    }

    /**
     * List calendars and regions for multi-kingdom calendar conversion scoped by world_id.
     *
     * @return array{world_id: string, calendars: list<array<string, mixed>>, regions: list<array<string, mixed>>}
     */
    public function listCalendarsAndRegions(string $worldId = World::DEFAULT_WORLD_ID): array
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;

        $calendars = Calendar::query()
            ->where('world_id', $cleanWorldId)
            ->orderByDesc('is_canonical')
            ->orderBy('id')
            ->get()
            ->map(static fn (Calendar $c): array => $c->toContractArray())
            ->values()
            ->all();

        if ($calendars === [] && $this->worldPacks !== null) {
            $pack = $this->worldPacks->getInternalWorldPack($cleanWorldId);
            $eras = is_array($pack['calendar_config']['eras'] ?? null) ? $pack['calendar_config']['eras'] : [];
            foreach ($eras as $era) {
                if (! is_array($era) || empty($era['id'])) {
                    continue;
                }
                $calendars[] = [
                    'id' => (string) $era['id'],
                    'world_id' => $cleanWorldId,
                    'name' => (string) ($era['name'] ?? $era['id']),
                    'era_label' => (string) ($era['era_label'] ?? $era['name'] ?? $era['id']),
                    'year_offset' => (int) ($era['year_offset'] ?? 0),
                    'is_canonical' => (bool) ($era['is_canonical'] ?? false),
                ];
            }
        }

        $regions = Region::query()
            ->where('world_id', $cleanWorldId)
            ->orderBy('id')
            ->get()
            ->map(static fn (Region $r): array => $r->toContractArray())
            ->values()
            ->all();

        return [
            'world_id' => $cleanWorldId,
            'calendars' => $calendars,
            'regions' => $regions,
        ];
    }

    /**
     * List all characters belonging to a user within a world_id, provisioning a minimalist starter if none exist.
     *
     * @return array{world_id: string, data: list<array<string, mixed>>, active_character_id: string}
     */
    public function listCharacters(string $userSub, string $worldId = World::DEFAULT_WORLD_ID): array
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;

        return $this->tracer->traceChild(
            'tidb.player_characters.list',
            ['db.system' => 'mysql', 'db.operation' => 'SELECT', 'db.sql.table' => 'player_characters', 'world_id' => $cleanWorldId],
            function () use ($userSub, $cleanWorldId): array {
                $characters = PlayerCharacter::query()
                    ->where('user_sub', $userSub)
                    ->where('world_id', $cleanWorldId)
                    ->orderByDesc('is_active')
                    ->orderBy('created_at')
                    ->get();

                if ($characters->isEmpty()) {
                    $starter = $this->createMinimalistStarter($userSub, $cleanWorldId);
                    $contracts = $this->enrichCharactersWithAssets([$starter->toContractArray()], $cleanWorldId);

                    return [
                        'world_id' => $cleanWorldId,
                        'data' => $contracts,
                        'active_character_id' => (string) $starter->id,
                    ];
                }

                $active = $characters->firstWhere('is_active', true);
                if ($active === null) {
                    $active = $characters->first();
                    if ($active !== null) {
                        $active->is_active = true;
                        $active->save();
                    }
                }

                $contracts = $this->enrichCharactersWithAssets(
                    $characters->map(static fn (PlayerCharacter $c): array => $c->toContractArray())->values()->all(),
                    $cleanWorldId,
                );

                return [
                    'world_id' => $cleanWorldId,
                    'data' => $contracts,
                    'active_character_id' => $active !== null ? (string) $active->id : '',
                ];
            },
        );
    }

    /**
     * Create a new nameless character with mandatory Star Calendar start time, unlimited positive age,
     * and whitelisted first-impression appearance only. Player-supplied names or skills are ignored.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createCharacter(string $userSub, array $input, string $worldId = World::DEFAULT_WORLD_ID): array
    {
        $policy = $this->resolveCreationPolicy(
            isset($input['world_id']) && is_string($input['world_id']) && trim($input['world_id']) !== ''
                ? trim($input['world_id'])
                : $worldId
        );
        $cleanWorldId = $policy['world_id'];

        return $this->tracer->traceChild(
            'tidb.player_characters.create',
            ['db.system' => 'mysql', 'db.operation' => 'INSERT', 'db.sql.table' => 'player_characters', 'world_id' => $cleanWorldId],
            function () use ($userSub, $input, $policy, $cleanWorldId): array {
                $shouldActivate = array_key_exists('activate', $input) ? (bool) $input['activate'] : true;
                $hasAny = PlayerCharacter::query()
                    ->where('user_sub', $userSub)
                    ->where('world_id', $cleanWorldId)
                    ->exists();
                if (! $hasAny) {
                    $shouldActivate = true;
                }

                $topPeriod = isset($input['time_period']) && is_string($input['time_period'])
                    ? $input['time_period']
                    : null;
                $startTime = StarCalendar::resolveCreationStartTime(
                    isset($input['starting_star_time']) && is_array($input['starting_star_time'])
                        ? $input['starting_star_time']
                        : $policy['default_start_time'],
                    $topPeriod,
                );
                $startTs = StarCalendar::toTimestamp($startTime);
                $age = max(1, (int) ($input['age'] ?? $policy['default_age']));
                $birth = StarCalendar::deriveBirth($startTime, $age);

                $rawVis = isset($input['visibility_profile']) && is_array($input['visibility_profile'])
                    ? $input['visibility_profile']
                    : [];
                if (! isset($rawVis['appearance_template']) && isset($input['appearance_template'])) {
                    $rawVis['appearance_template'] = (string) $input['appearance_template'];
                }
                $visibility = $this->normalizeWhitelistedVisibility($rawVis, $policy);
                $appearanceTemplate = $visibility['appearance_template'];
                $identityCard = $this->defaultIdentityCard($startTime, $policy['default_origin_label']);

                $history = [
                    [
                        'id' => strtoupper((string) Str::ulid()),
                        'field' => 'origin',
                        'value' => $policy['default_origin_label'],
                        'star_time' => $startTime,
                        'star_timestamp' => $startTs,
                        'suspected' => false,
                        'source' => 'character_creation',
                    ],
                ];

                $character = DB::transaction(function () use (
                    $userSub,
                    $cleanWorldId,
                    $shouldActivate,
                    $policy,
                    $appearanceTemplate,
                    $visibility,
                    $identityCard,
                    $startTime,
                    $startTs,
                    $birth,
                    $age,
                    $history,
                ): PlayerCharacter {
                    if ($shouldActivate) {
                        PlayerCharacter::query()
                            ->where('user_sub', $userSub)
                            ->where('world_id', $cleanWorldId)
                            ->update(['is_active' => false]);
                    }

                    $created = PlayerCharacter::query()->create([
                        'id' => strtoupper((string) Str::ulid()),
                        'user_sub' => $userSub,
                        'world_id' => $cleanWorldId,
                        'name' => $policy['default_actor_label'],
                        'is_active' => $shouldActivate,
                        'appearance_template' => $appearanceTemplate,
                        'visibility_profile' => $visibility,
                        'identity_card' => $identityCard,
                        'starting_star_time' => $startTime,
                        'current_star_time' => $startTime,
                        'current_star_timestamp' => $startTs,
                        'birth_star_year' => $birth['birth_star_year'],
                        'birth_star_timestamp' => $birth['birth_star_timestamp'],
                        'age' => $age,
                        'suspected_fields' => [],
                        'card_history' => $history,
                    ]);

                    $equipLabels = array_values(array_filter(array_map(
                        static fn (array $e): string => (string) ($e['value'] ?? ''),
                        $visibility['visible_equipment'] ?? [],
                    )));
                    $this->economy?->provisionStarterAssetsForCharacter($created, $policy, $equipLabels, $startTs);

                    return $created;
                });

                return $this->enrichCharactersWithAssets([$character->toContractArray()], $cleanWorldId)[0];
            },
        );
    }

    /**
     * Append-only story-driven identity update (called by internal narrative extraction, never player PATCH).
     * Writes both BOB-6 CardEntry objects (with Star Calendar timestamp) and BOB-9 card_history.
     *
     * @return array<string, mixed>
     */
    public function appendStoryCardEvent(
        string $userSub,
        string $characterId,
        string $field,
        string $value,
        bool $suspected = false,
        string $source = 'story_dialogue',
        ?string $note = null,
    ): array {
        $character = $this->findOwnedCharacterOrFail($userSub, $characterId);
        $cleanValue = mb_substr(trim($value), 0, 120);
        if ($cleanValue === '') {
            return $character->toContractArray();
        }

        $card = is_array($character->identity_card) ? $character->identity_card : $this->defaultIdentityCard();
        $suspectedFields = is_array($character->suspected_fields) ? $character->suspected_fields : [];
        $history = is_array($character->card_history) ? $character->card_history : [];
        $currentStarTime = is_array($character->current_star_time)
            ? StarCalendar::normalize($character->current_star_time)
            : StarCalendar::defaultStartTime();
        $currentStarTs = $character->current_star_timestamp
            ? (int) $character->current_star_timestamp
            : StarCalendar::toTimestamp($currentStarTime);
        $nowIso = Carbon::now('UTC')->toIso8601String();

        $isContradiction = false;
        if ($field === 'name') {
            $names = PlayerCharacter::normalizeEntryList($card['names'] ?? []);
            if ($character->name !== self::DEFAULT_NAME && $character->name !== $cleanValue) {
                $isContradiction = true;
                foreach ($names as &$existingName) {
                    if ($existingName['status'] === PlayerCharacter::STATUS_CONFIRMED) {
                        $existingName['status'] = PlayerCharacter::STATUS_SUSPECTED;
                    }
                }
                unset($existingName);
            } elseif ($character->name === self::DEFAULT_NAME) {
                $character->name = mb_substr($cleanValue, 0, 64);
            }

            $finalStatus = ($suspected || $isContradiction)
                ? PlayerCharacter::STATUS_SUSPECTED
                : PlayerCharacter::STATUS_CONFIRMED;

            if (! $this->hasEntryValue($names, $cleanValue)) {
                $names[] = [
                    'value' => $cleanValue,
                    'status' => $finalStatus,
                    'recorded_at' => $nowIso,
                    'recorded_star_time' => $currentStarTime,
                    'note' => $note ?? ($isContradiction ? '改口自稱新名字，待確認' : '故事中自報姓名'),
                ];
            }
            $card['names'] = $names;

            $titles = PlayerCharacter::normalizeEntryList($card['titles'] ?? []);
            if (! $this->hasEntryValue($titles, $cleanValue)) {
                $titles[] = [
                    'value' => $cleanValue,
                    'status' => $finalStatus,
                    'recorded_at' => $nowIso,
                    'recorded_star_time' => $currentStarTime,
                    'note' => $note ?? ($isContradiction ? '與先前記錄稱呼矛盾' : '自報稱呼'),
                ];
                $card['titles'] = $titles;
            }
        } elseif (in_array($field, ['origins', 'titles', 'skills', 'passives', 'items'], true)) {
            $existing = PlayerCharacter::normalizeEntryList($card[$field] ?? []);
            if (! $this->hasEntryValue($existing, $cleanValue)) {
                $existing[] = [
                    'value' => $cleanValue,
                    'status' => $suspected ? PlayerCharacter::STATUS_SUSPECTED : PlayerCharacter::STATUS_CONFIRMED,
                    'recorded_at' => $nowIso,
                    'recorded_star_time' => $currentStarTime,
                    'note' => $note,
                ];
                $card[$field] = $existing;
            }
        }

        $finalSuspected = $suspected || $isContradiction;
        if ($finalSuspected) {
            $list = isset($suspectedFields[$field]) && is_array($suspectedFields[$field]) ? $suspectedFields[$field] : [];
            if (! in_array($cleanValue, $list, true)) {
                $list[] = $cleanValue;
            }
            $suspectedFields[$field] = $list;
        }

        $history[] = [
            'id' => strtoupper((string) Str::ulid()),
            'field' => $field,
            'value' => $cleanValue,
            'star_time' => $currentStarTime,
            'star_timestamp' => $currentStarTs,
            'suspected' => $finalSuspected,
            'source' => $source,
        ];

        $character->identity_card = $card;
        $character->suspected_fields = $suspectedFields;
        $character->card_history = $history;
        $character->save();

        return $character->toContractArray();
    }

    /**
     * Switch the user's active character.
     *
     * @return array<string, mixed>
     */
    public function activateCharacter(string $userSub, string $characterId): array
    {
        return $this->tracer->traceChild(
            'tidb.player_characters.activate',
            ['db.system' => 'mysql', 'db.operation' => 'UPDATE', 'db.sql.table' => 'player_characters'],
            function () use ($userSub, $characterId): array {
                $character = $this->findOwnedCharacterOrFail($userSub, $characterId);
                $worldId = (string) ($character->world_id ?: World::DEFAULT_WORLD_ID);

                DB::transaction(function () use ($userSub, $worldId, $character): void {
                    PlayerCharacter::query()
                        ->where('user_sub', $userSub)
                        ->where('world_id', $worldId)
                        ->update(['is_active' => false]);

                    $character->is_active = true;
                    $character->save();
                });

                return $this->enrichCharactersWithAssets([$character->refresh()->toContractArray()], $worldId)[0];
            },
        );
    }

    /**
     * List NPC knowledge facts recorded for a character, optionally filtered by npc_id and causality star_timestamp <= T.
     *
     * @return list<array<string, mixed>>
     */
    public function listNpcKnowledge(
        string $userSub,
        string $characterId,
        ?string $npcId = null,
        ?int $asOfStarTimestamp = null,
    ): array {
        $character = $this->findOwnedCharacterOrFail($userSub, $characterId);

        return $this->tracer->traceChild(
            'tidb.npc_character_knowledge.list',
            ['db.system' => 'mysql', 'db.operation' => 'SELECT', 'db.sql.table' => 'npc_character_knowledge'],
            function () use ($character, $characterId, $npcId, $asOfStarTimestamp): array {
                $worldId = (string) ($character->world_id ?: World::DEFAULT_WORLD_ID);
                $query = NpcCharacterKnowledge::query()
                    ->where('world_id', $worldId)
                    ->where('target_character_id', $characterId)
                    ->where('visibility', NpcCharacterKnowledge::VISIBILITY_CHARACTER)
                    ->orderByDesc('learned_star_timestamp')
                    ->orderByDesc('learned_at')
                    ->orderByDesc('id');

                if ($npcId !== null && $npcId !== '') {
                    $query->where('npc_id', $npcId);
                }

                $cutoff = $asOfStarTimestamp ?? ($character->current_star_timestamp ? (int) $character->current_star_timestamp : null);
                if ($cutoff !== null && $cutoff > 0) {
                    $query->where(static function ($q) use ($cutoff): void {
                        $q->where('learned_star_timestamp', '<=', $cutoff)
                            ->orWhere('learned_star_timestamp', '=', 0);
                    });
                }

                return $query
                    ->get()
                    ->map(static fn (NpcCharacterKnowledge $item): array => $item->toContractArray())
                    ->values()
                    ->all();
            },
        );
    }

    /**
     * Append a Star-Calendar-dated, sourced knowledge record for an NPC about a character.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function recordNpcKnowledge(string $userSub, string $characterId, array $input): array
    {
        $character = $this->findOwnedCharacterOrFail($userSub, $characterId);

        return $this->tracer->traceChild(
            'tidb.npc_character_knowledge.create',
            ['db.system' => 'mysql', 'db.operation' => 'INSERT', 'db.sql.table' => 'npc_character_knowledge'],
            function () use ($character, $characterId, $input): array {
                $learnedAt = isset($input['learned_at']) && trim((string) $input['learned_at']) !== ''
                    ? Carbon::parse((string) $input['learned_at'])->utc()
                    : Carbon::now('UTC');

                if (isset($input['learned_star_time']) && is_array($input['learned_star_time'])) {
                    $starTime = StarCalendar::normalize($input['learned_star_time']);
                } elseif (is_array($character->current_star_time)) {
                    $starTime = StarCalendar::normalize($character->current_star_time);
                } else {
                    $starTime = StarCalendar::defaultStartTime();
                }
                $starTs = StarCalendar::toTimestamp($starTime);

                $visibility = isset($input['visibility']) && in_array(
                    (string) $input['visibility'],
                    [NpcCharacterKnowledge::VISIBILITY_CHARACTER, NpcCharacterKnowledge::VISIBILITY_WORLD],
                    true,
                )
                    ? (string) $input['visibility']
                    : NpcCharacterKnowledge::VISIBILITY_CHARACTER;

                $record = NpcCharacterKnowledge::query()->create([
                    'id' => strtoupper((string) Str::ulid()),
                    'world_id' => (string) ($character->world_id ?: World::DEFAULT_WORLD_ID),
                    'npc_id' => trim((string) $input['npc_id']),
                    'target_character_id' => $characterId,
                    'visibility' => $visibility,
                    'fact_category' => trim((string) $input['fact_category']),
                    'fact_content' => mb_substr(trim((string) $input['fact_content']), 0, 255),
                    'source_type' => trim((string) $input['source_type']),
                    'source_actor_id' => isset($input['source_actor_id']) && trim((string) $input['source_actor_id']) !== ''
                        ? trim((string) $input['source_actor_id'])
                        : null,
                    'source_actor_name' => mb_substr(trim((string) $input['source_actor_name']), 0, 120),
                    'room_id' => isset($input['room_id']) && trim((string) $input['room_id']) !== ''
                        ? trim((string) $input['room_id'])
                        : null,
                    'learned_at' => $learnedAt,
                    'learned_star_time' => $starTime,
                    'learned_star_timestamp' => $starTs,
                    'is_suspected' => (bool) ($input['is_suspected'] ?? false),
                ]);

                return $record->toContractArray();
            },
        );
    }

    public function deleteNpcKnowledge(string $userSub, string $characterId, string $knowledgeId): void
    {
        $this->findOwnedCharacterOrFail($userSub, $characterId);

        $deleted = NpcCharacterKnowledge::query()
            ->where('id', $knowledgeId)
            ->where('target_character_id', $characterId)
            ->delete();

        if ($deleted === 0) {
            throw (new ModelNotFoundException)->setModel(NpcCharacterKnowledge::class, [$knowledgeId]);
        }
    }

    private function findOwnedCharacterOrFail(string $userSub, string $characterId): PlayerCharacter
    {
        $character = PlayerCharacter::query()
            ->where('id', $characterId)
            ->where('user_sub', $userSub)
            ->first();

        if ($character === null) {
            throw (new ModelNotFoundException)->setModel(PlayerCharacter::class, [$characterId]);
        }

        return $character;
    }

    /**
     * @param  list<array<string, mixed>>  $contracts
     * @return list<array<string, mixed>>
     */
    private function enrichCharactersWithAssets(array $contracts, string $worldId): array
    {
        if ($this->economy === null) {
            return $contracts;
        }

        return $this->economy->attachAssetsToCharacters($contracts, $worldId);
    }

    private function createMinimalistStarter(string $userSub, string $worldId = World::DEFAULT_WORLD_ID): PlayerCharacter
    {
        $policy = $this->resolveCreationPolicy($worldId);
        $startTime = $policy['default_start_time'];
        $startTs = StarCalendar::toTimestamp($startTime);
        $age = $policy['default_age'];
        $birth = StarCalendar::deriveBirth($startTime, $age);

        $starter = PlayerCharacter::query()->create([
            'id' => strtoupper((string) Str::ulid()),
            'user_sub' => $userSub,
            'world_id' => $policy['world_id'],
            'name' => $policy['default_actor_label'],
            'is_active' => true,
            'appearance_template' => $policy['default_appearance_template'],
            'visibility_profile' => $this->normalizeWhitelistedVisibility(
                ['appearance_template' => $policy['default_appearance_template']],
                $policy,
            ),
            'identity_card' => $this->defaultIdentityCard($startTime, $policy['default_origin_label']),
            'starting_star_time' => $startTime,
            'current_star_time' => $startTime,
            'current_star_timestamp' => $startTs,
            'birth_star_year' => $birth['birth_star_year'],
            'birth_star_timestamp' => $birth['birth_star_timestamp'],
            'age' => $age,
            'suspected_fields' => [],
            'card_history' => [
                [
                    'id' => strtoupper((string) Str::ulid()),
                    'field' => 'origin',
                    'value' => $policy['default_origin_label'],
                    'star_time' => $startTime,
                    'star_timestamp' => $startTs,
                    'suspected' => false,
                    'source' => 'character_creation',
                ],
            ],
        ]);

        $this->economy?->provisionStarterAssetsForCharacter($starter, $policy, [], $startTs);

        return $starter;
    }

    /**
     * @param  ?array{year: int, month: int, day: int, hour: int, minute: int}  $startTime
     * @return array{
     *     names: list<mixed>,
     *     origins: list<array{value: string, status: string, recorded_at: string, recorded_star_time: array<string, int>, note: string}>,
     *     titles: list<mixed>,
     *     skills: list<mixed>,
     *     passives: list<mixed>,
     *     items: list<mixed>,
     *     backstory: string
     * }
     */
    private function defaultIdentityCard(?array $startTime = null, string $defaultOrigin = '旅人'): array
    {
        $starTime = $startTime ?? StarCalendar::defaultStartTime();

        return [
            'names' => [],
            'origins' => [
                [
                    'value' => $defaultOrigin,
                    'status' => PlayerCharacter::STATUS_CONFIRMED,
                    'recorded_at' => Carbon::now('UTC')->toIso8601String(),
                    'recorded_star_time' => $starTime,
                    'note' => '初入世界的起始身分',
                ],
            ],
            'titles' => [],
            'skills' => [],
            'passives' => [],
            'items' => [],
            'backstory' => '',
        ];
    }

    /**
     * Strictly normalize visibility_profile against whitelisted starter templates of the active WorldPack.
     *
     * @param  mixed  $raw
     * @param  ?array<string, mixed>  $policy
     * @return array{race: string, gender: string, body_type: string, appearance_template: string, appearance_notes: string, visible_equipment: list<array{value: string, status: string, recorded_at: string, note: string}>}
     */
    private function normalizeWhitelistedVisibility(mixed $raw, ?array $policy = null): array
    {
        $in = is_array($raw) ? $raw : [];
        $resolvedPolicy = $policy ?? $this->resolveCreationPolicy(World::DEFAULT_WORLD_ID);

        /** @var list<string> $raceList */
        $raceList = $resolvedPolicy['races'];
        /** @var list<string> $genderList */
        $genderList = $resolvedPolicy['genders'];
        /** @var list<string> $bodyList */
        $bodyList = $resolvedPolicy['body_types'];
        /** @var array<string, string> $templates */
        $templates = $resolvedPolicy['appearance_templates'];
        /** @var list<string> $equipList */
        $equipList = $resolvedPolicy['visible_equipment'];

        $race = trim((string) ($in['race'] ?? $raceList[0]));
        if (! in_array($race, $raceList, true)) {
            $race = $raceList[0];
        }

        $gender = trim((string) ($in['gender'] ?? $genderList[0]));
        if (! in_array($gender, $genderList, true)) {
            $gender = $genderList[0];
        }

        $bodyType = trim((string) ($in['body_type'] ?? $bodyList[0]));
        if (! in_array($bodyType, $bodyList, true)) {
            $bodyType = $bodyList[0];
        }

        $defaultTpl = (string) ($resolvedPolicy['default_appearance_template'] ?? array_key_first($templates));
        $tpl = trim((string) ($in['appearance_template'] ?? $defaultTpl));
        if (! array_key_exists($tpl, $templates)) {
            $tpl = $defaultTpl;
        }

        $nowIso = Carbon::now('UTC')->toIso8601String();
        $equipment = [];
        $seenEq = [];
        if (isset($in['visible_equipment']) && is_array($in['visible_equipment'])) {
            foreach ($in['visible_equipment'] as $item) {
                $clean = is_array($item) ? trim((string) ($item['value'] ?? '')) : trim((string) $item);
                if (in_array($clean, $equipList, true) && ! isset($seenEq[$clean])) {
                    $seenEq[$clean] = true;
                    $equipment[] = [
                        'value' => $clean,
                        'status' => PlayerCharacter::STATUS_CONFIRMED,
                        'recorded_at' => $nowIso,
                        'note' => '創角初始行裝',
                    ];
                }
            }
        }

        return [
            'race' => $race,
            'gender' => $gender,
            'body_type' => $bodyType,
            'appearance_template' => $tpl,
            'appearance_notes' => $templates[$tpl] ?? $resolvedPolicy['default_appearance_notes'],
            'visible_equipment' => $equipment,
        ];
    }

    /**
     * @param  list<mixed>  $items
     * @return list<string>
     */
    private function extractLabelsOrKeys(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            } elseif (is_array($item)) {
                $val = trim((string) ($item['label'] ?? $item['key'] ?? ''));
                if ($val !== '') {
                    $out[] = $val;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>  $entries
     */
    private function hasEntryValue(array $entries, string $value): bool
    {
        foreach ($entries as $entry) {
            if (mb_strtolower($entry['value']) === mb_strtolower($value) && $entry['status'] !== PlayerCharacter::STATUS_HISTORICAL) {
                return true;
            }
        }

        return false;
    }
}
