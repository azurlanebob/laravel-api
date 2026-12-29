<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Services;

use App\Modules\ChatHotPath\Models\ActorAvatar;
use App\Modules\Economy\Services\EconomyService;
use App\Modules\PlayerIdentity\Contracts\CreationParserClientInterface;
use App\Modules\PlayerIdentity\Exceptions\CreationParserUnavailableException;
use App\Modules\PlayerIdentity\Exceptions\SuspectedEntryResolutionException;
use App\Modules\PlayerIdentity\Models\Calendar;
use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Modules\PlayerIdentity\Models\Region;
use App\Modules\PlayerIdentity\Support\RaceAttributeCalculator;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use App\Modules\World\Services\WorldPackService;
use App\Support\Tracing\OtlpTracer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        'stunning' => '出眾容貌，清冽絕美令人過目難忘',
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
        private readonly ?CreationParserClientInterface $creationParser = null,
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
                $playableRaces = array_values(array_filter(
                    $pack['races'],
                    static fn (mixed $item): bool => ! is_array($item) || (($item['playable'] ?? true) !== false && ($item['entity_kind'] ?? 'sentient') !== 'creature'),
                ));
                $extracted = $this->extractLabelsOrKeys($playableRaces);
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
            'allow_unlimited_starting_wealth' => (bool) ($policy['allow_unlimited_starting_wealth'] ?? true),
            'max_starting_equipment_tier' => max(1, (int) ($policy['max_starting_equipment_tier'] ?? 1)),
            'max_starting_traits' => max(1, (int) ($policy['max_starting_traits'] ?? 2)),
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
     * Preview an advanced natural-language character creation by calling go-chat AI translation,
     * applying deterministic Layer 1 policy gating, and issuing a short-lived preview_token.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function previewAdvancedCreation(string $userSub, array $input, string $worldId = World::DEFAULT_WORLD_ID): array
    {
        if ($this->creationParser === null) {
            throw new CreationParserUnavailableException;
        }

        $policy = $this->resolveCreationPolicy($worldId);
        $cleanWorldId = $policy['world_id'];
        $pack = $this->worldPacks?->getInternalWorldPack($cleanWorldId);
        $description = trim((string) ($input['description'] ?? ''));
        $locale = trim((string) ($input['locale'] ?? 'zh-TW')) ?: 'zh-TW';
        $customRaceRequested = (bool) ($input['custom_race_requested'] ?? false);
        $explicitOverrides = is_array($input['explicit_overrides'] ?? null) ? $input['explicit_overrides'] : [];

        // Layer 1 fast forbidden concepts guardrail before invoking go-chat
        if ($this->containsForbiddenConcept($description, $pack)) {
            throw ValidationException::withMessages([
                'description' => ['這段描述中包含不屬於當前世界觀的事物，請以符合世界背景的筆觸重新形容這位旅人。'],
            ]);
        }

        $parsed = $this->creationParser->parseCreation([
            'world_id' => $cleanWorldId,
            'description' => $description,
            'locale' => $locale,
            'custom_race_requested' => $customRaceRequested,
            'explicit_overrides' => [
                'race' => (string) ($explicitOverrides['race'] ?? ''),
                'gender' => (string) ($explicitOverrides['gender'] ?? ''),
                'body_type' => (string) ($explicitOverrides['body_type'] ?? ''),
                'appearance_template' => (string) ($explicitOverrides['appearance_template'] ?? ''),
                'visible_equipment' => is_array($explicitOverrides['visible_equipment'] ?? null)
                    ? array_values($explicitOverrides['visible_equipment'])
                    : [],
            ],
        ]);

        if (($parsed['status'] ?? '') === 'rejected') {
            $msg = trim((string) ($parsed['message'] ?? '這段描述與當前世界觀不符，請調整後再試。'));
            throw ValidationException::withMessages([
                'description' => [$msg],
            ]);
        }

        // Layer 1 deterministic gating
        $characterName = mb_substr(trim((string) ($parsed['character_name'] ?? '')), 0, 64);
        if ($characterName === $policy['default_actor_label'] || $this->containsForbiddenConcept($characterName, $pack)) {
            $characterName = '';
        }

        $resolvedRace = (string) ($parsed['race'] ?? $policy['races'][0]);
        $customRace = null;
        if (! $customRaceRequested && ! empty($explicitOverrides['race'])) {
            $overrideRace = trim((string) $explicitOverrides['race']);
            if (in_array($overrideRace, $policy['races'], true)) {
                $resolvedRace = $overrideRace;
            }
        } elseif (! in_array($resolvedRace, $policy['races'], true)) {
            $candidateCustom = is_array($parsed['custom_race'] ?? null) ? $parsed['custom_race'] : null;
            if ($candidateCustom !== null && $this->isValidCustomRace($candidateCustom, $pack)) {
                $customRace = RaceAttributeCalculator::enforceCustomRaceBalance([
                    'key' => (string) $candidateCustom['key'],
                    'label' => trim((string) $candidateCustom['label']),
                    'translations' => is_array($candidateCustom['translations'] ?? null) ? $candidateCustom['translations'] : [],
                    'public_description' => trim((string) ($candidateCustom['public_description'] ?? $candidateCustom['label'])),
                    'visual_traits' => trim((string) ($candidateCustom['visual_traits'] ?? $candidateCustom['public_description'] ?? '')),
                    'visual_prompt_en' => trim((string) ($candidateCustom['visual_prompt_en'] ?? 'fantasy humanoid traveler')),
                    'mandatory_visual_traits_en' => trim((string) ($candidateCustom['mandatory_visual_traits_en'] ?? $candidateCustom['visual_prompt_en'] ?? '')),
                    'height_range_cm' => is_array($candidateCustom['height_range_cm'] ?? null) ? $candidateCustom['height_range_cm'] : null,
                    'weight_range_kg' => is_array($candidateCustom['weight_range_kg'] ?? null) ? $candidateCustom['weight_range_kg'] : null,
                    'attribute_ranges' => is_array($candidateCustom['attribute_ranges'] ?? null) ? $candidateCustom['attribute_ranges'] : null,
                    'skin_tone_range' => is_array($candidateCustom['skin_tone_range'] ?? null) ? $candidateCustom['skin_tone_range'] : null,
                    'natural_lifespan_years' => $candidateCustom['natural_lifespan_years'] ?? null,
                ]);
                $resolvedRace = $customRace['label'];
            } else {
                $resolvedRace = $policy['races'][0];
            }
        }

        $gender = trim((string) ($parsed['gender'] ?? $policy['genders'][0]));
        if (! empty($explicitOverrides['gender']) && in_array((string) $explicitOverrides['gender'], $policy['genders'], true)) {
            $gender = (string) $explicitOverrides['gender'];
        } elseif (! in_array($gender, $policy['genders'], true)) {
            $gender = $policy['genders'][0];
        }

        $bodyType = trim((string) ($parsed['body_type'] ?? $policy['body_types'][0]));
        if (! empty($explicitOverrides['body_type']) && in_array((string) $explicitOverrides['body_type'], $policy['body_types'], true)) {
            $bodyType = (string) $explicitOverrides['body_type'];
        } elseif (! in_array($bodyType, $policy['body_types'], true)) {
            $bodyType = $policy['body_types'][0];
        }

        $appearanceNotes = trim((string) ($parsed['appearance_notes'] ?? '')) ?: $policy['default_appearance_notes'];
        $appearanceNotesEN = trim((string) ($parsed['appearance_notes_en'] ?? '')) ?: 'ordinary medieval traveler appearance';
        $appearanceTranslations = is_array($parsed['appearance_translations'] ?? null) ? $parsed['appearance_translations'] : [];
        $appearanceTranslations['en'] = $appearanceNotesEN;
        $appearanceTranslations[$locale] = $appearanceNotes;

        $originLabel = mb_substr(trim((string) ($parsed['origin_label'] ?? $policy['default_origin_label'])), 0, 60)
            ?: $policy['default_origin_label'];
        $originNote = mb_substr(trim((string) ($parsed['origin_note'] ?? '')), 0, 120);

        // Equipment tier gating (Tier 1 starter cap) & manual whitelist union
        $maxTier = (int) ($policy['max_starting_equipment_tier'] ?? 1);
        $equippedItems = [];
        $carriedItems = [];
        $downgradedNotices = [];

        // Keep manually selected whitelist gear if user explicitly picked any
        if (! empty($explicitOverrides['visible_equipment']) && is_array($explicitOverrides['visible_equipment'])) {
            foreach (array_slice($explicitOverrides['visible_equipment'], 0, 5) as $eqLabel) {
                $cleanEq = trim((string) $eqLabel);
                if (in_array($cleanEq, $policy['visible_equipment'], true)) {
                    $equippedItems[] = [
                        'name' => $cleanEq,
                        'name_en' => $cleanEq,
                        'translations' => ['zh-TW' => $cleanEq],
                        'category' => 'narrative',
                        'was_downgraded' => false,
                    ];
                }
            }
        }

        foreach (is_array($parsed['equipment'] ?? null) ? $parsed['equipment'] : [] as $rawEq) {
            if (! is_array($rawEq)) {
                continue;
            }
            $origName = trim((string) ($rawEq['name'] ?? ''));
            $origEN = trim((string) ($rawEq['name_en'] ?? $origName));
            if ($origName === '' || $this->containsForbiddenConcept($origName.' '.$origEN, $pack)) {
                continue;
            }
            $isHeirloom = ! empty($rawEq['is_heirloom']) || (($rawEq['category'] ?? '') === 'heirloom');
            $reqTier = max(1, (int) ($rawEq['requested_tier'] ?? 1));
            $wasDowngraded = ! $isHeirloom && ($reqTier > $maxTier || ! empty($rawEq['was_downgraded']));
            $finalName = $origName;
            $finalEN = $origEN;
            if ($wasDowngraded) {
                $finalName = trim((string) ($rawEq['downgraded_name'] ?? '')) ?: "尋常的{$origName}";
                $finalEN = trim((string) ($rawEq['downgraded_name_en'] ?? '')) ?: "Ordinary {$origEN}";
                $downgradedNotices[] = "{$origName} ➔ {$finalName}";
            }

            $placement = ($rawEq['placement'] ?? 'equipped') === 'carried' ? 'carried' : 'equipped';
            $entry = [
                'name' => mb_substr($finalName, 0, 120),
                'name_en' => mb_substr($finalEN, 0, 120),
                'translations' => is_array($rawEq['translations'] ?? null) ? $rawEq['translations'] : [],
                'category' => $isHeirloom && ! in_array(($rawEq['category'] ?? ''), ['weapon', 'armor'], true)
                    ? 'heirloom'
                    : (string) ($rawEq['category'] ?? 'narrative'),
                'is_heirloom' => $isHeirloom,
                'base_value_copper' => max(0, (int) ($rawEq['base_value_copper'] ?? 0)),
                'was_downgraded' => $wasDowngraded,
            ];

            if ($placement === 'equipped' && count($equippedItems) < 5) {
                $equippedItems[] = $entry;
            } elseif (count($carriedItems) < 10) {
                $carriedItems[] = $entry;
            }
        }

        // Wealth split (no hard cap, gold_bar physical bullion for >= 1,000,000 copper)
        $wealthRaw = is_array($parsed['wealth'] ?? null) ? $parsed['wealth'] : [];
        $wealthMentioned = (bool) ($wealthRaw['mentioned'] ?? false);
        $totalCopper = max(0, (int) ($wealthRaw['total_copper'] ?? 0));
        $wealthNotes = [];
        foreach (is_array($wealthRaw['notes'] ?? null) ? $wealthRaw['notes'] : [] as $wNote) {
            if (is_array($wNote) && ! empty($wNote['name'])) {
                $wealthNotes[] = [
                    'name' => mb_substr(trim((string) $wNote['name']), 0, 120),
                    'name_en' => mb_substr(trim((string) ($wNote['name_en'] ?? $wNote['name'])), 0, 120),
                    'translations' => is_array($wNote['translations'] ?? null) ? $wNote['translations'] : [],
                    'value_copper' => max(0, (int) ($wNote['value_copper'] ?? 0)),
                ];
            }
        }

        $hasWorldCurrencies = $this->economy !== null && $this->economy->listWorldCurrencies($cleanWorldId) !== [];
        $goldBarValue = 1000000;
        if (! $wealthMentioned && $totalCopper === 0 && $wealthNotes === []) {
            $walletCopper = $hasWorldCurrencies ? (int) $policy['default_starting_balance'] : 0;
            $goldBars = 0;
        } else {
            if (! $policy['allow_unlimited_starting_wealth']) {
                $totalCopper = min($totalCopper, (int) $policy['default_starting_balance']);
            }
            $goldBars = intdiv($totalCopper, $goldBarValue);
            $walletCopper = $hasWorldCurrencies ? ($totalCopper % $goldBarValue) : 0;
        }

        // Background traits (capped at max_starting_traits, hidden from NPCs)
        $maxTraits = (int) ($policy['max_starting_traits'] ?? 2);
        $traits = [];
        foreach (is_array($parsed['traits'] ?? null) ? $parsed['traits'] : [] as $tr) {
            if (! is_array($tr) || empty($tr['value'])) {
                continue;
            }
            $val = mb_substr(trim((string) $tr['value']), 0, 80);
            if ($val === '' || $this->containsForbiddenConcept($val, $pack)) {
                continue;
            }
            $traits[] = [
                'type' => ($tr['type'] ?? '') === 'skill' ? 'skill' : 'passive',
                'value' => $val,
                'note' => mb_substr(trim((string) ($tr['note'] ?? '創角初始背景特質')), 0, 120),
            ];
            if (count($traits) >= $maxTraits) {
                break;
            }
        }

        $previewToken = 'prev_'.strtolower((string) Str::ulid());
        $raceData = $customRace ?? RaceAttributeCalculator::findRaceData(
            is_array($pack['races'] ?? null) ? $pack['races'] : [],
            $resolvedRace,
        );
        $attrHints = is_array($parsed['attribute_hints'] ?? null) ? $parsed['attribute_hints'] : null;
        $rawAppProfile = is_array($parsed['appearance_profile'] ?? null) ? $parsed['appearance_profile'] : null;
        $rawMutableApp = is_array($parsed['mutable_appearance'] ?? null) ? $parsed['mutable_appearance'] : null;
        $generatedPhys = RaceAttributeCalculator::generateForCharacter(
            $raceData,
            $gender,
            $bodyType,
            $previewToken,
            $attrHints,
            $rawAppProfile,
            $rawMutableApp,
        );
        $previewNarrativeAttrs = RaceAttributeCalculator::buildNarrativeAttributes(
            $generatedPhys['base_attributes'],
            $generatedPhys['adult_height_cm'],
            $generatedPhys['adult_weight_kg'],
            $raceData,
            (float) ($policy['default_age'] ?? 20),
            RaceAttributeCalculator::adultAge($generatedPhys['natural_lifespan_years']),
            $bodyType,
            $generatedPhys['mutable_appearance'],
        );

        $previewRecord = [
            'user_sub' => $userSub,
            'world_id' => $cleanWorldId,
            'locale' => $locale,
            'character_name' => $characterName,
            'race' => $resolvedRace,
            'custom_race' => $customRace,
            'gender' => $gender,
            'body_type' => $bodyType,
            'appearance_template' => 'custom',
            'appearance_notes' => $appearanceNotes,
            'appearance_notes_en' => $appearanceNotesEN,
            'appearance_translations' => $appearanceTranslations,
            'origin_label' => $originLabel,
            'origin_note' => $originNote,
            'equipped_items' => $equippedItems,
            'carried_items' => $carriedItems,
            'wallet_copper' => $walletCopper,
            'gold_bars' => $goldBars,
            'wealth_notes' => $wealthNotes,
            'traits' => $traits,
            'adult_height_cm' => $generatedPhys['adult_height_cm'],
            'adult_weight_kg' => $generatedPhys['adult_weight_kg'],
            'natural_lifespan_years' => $generatedPhys['natural_lifespan_years'],
            'base_attributes' => $generatedPhys['base_attributes'],
            'appearance_profile' => $generatedPhys['appearance_profile'],
            'mutable_appearance' => $generatedPhys['mutable_appearance'],
        ];

        Cache::put($this->previewCacheKey($userSub, $previewToken), $previewRecord, 900);

        return [
            'preview_token' => $previewToken,
            'expires_in_sec' => 900,
            'world_id' => $cleanWorldId,
            'character_name' => $characterName !== '' ? $characterName : null,
            'display_traveler_name' => $characterName !== '' ? $characterName : $policy['default_actor_label'],
            'race' => $resolvedRace,
            'is_new_world_race' => $customRace !== null,
            'custom_race' => $customRace !== null ? [
                'key' => $customRace['key'],
                'label' => $customRace['label'],
                'translations' => $customRace['translations'],
                'public_description' => $customRace['public_description'],
            ] : null,
            'gender' => $gender,
            'body_type' => $bodyType,
            'appearance_notes' => $appearanceNotes,
            'appearance_notes_en' => $appearanceNotesEN,
            'narrative_attributes' => $previewNarrativeAttrs,
            'origin_label' => $originLabel,
            'equipped_items' => array_map(static fn (array $i): array => [
                'name' => $i['name'],
                'category' => (string) ($i['category'] ?? 'narrative'),
                'is_heirloom' => (bool) ($i['is_heirloom'] ?? false),
                'base_value_copper' => (int) ($i['base_value_copper'] ?? 0),
                'was_downgraded' => (bool) $i['was_downgraded'],
            ], $equippedItems),
            'carried_items' => array_map(static fn (array $i): array => [
                'name' => $i['name'],
                'category' => (string) ($i['category'] ?? 'narrative'),
                'is_heirloom' => (bool) ($i['is_heirloom'] ?? false),
                'base_value_copper' => (int) ($i['base_value_copper'] ?? 0),
                'was_downgraded' => (bool) $i['was_downgraded'],
            ], $carriedItems),
            'wallet_copper' => $walletCopper,
            'gold_bars' => $goldBars,
            'wealth_notes' => array_map(static fn (array $n): string => $n['name'], $wealthNotes),
            'traits' => $traits,
            'downgraded_notices' => $downgradedNotices,
        ];
    }

    /**
     * Create a new character (either quick whitelist mode or Layer-1-verified advanced preview token).
     * Self-chosen personal names and starting traits remain 100% hidden from all NPCs at creation.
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
        $previewToken = isset($input['preview_token']) && is_string($input['preview_token'])
            ? trim($input['preview_token'])
            : '';

        if ($previewToken !== '') {
            return $this->createCharacterFromPreview($userSub, $input, $policy, $cleanWorldId, $previewToken);
        }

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
                $resolvedStart = $this->resolveStartingLocationWithPosition(
                    isset($input['starting_location']) && is_string($input['starting_location']) ? $input['starting_location'] : null,
                    $cleanWorldId,
                    $startTs,
                );
                $startingLocation = $resolvedStart['location'];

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
                    $startingLocation,
                    $resolvedStart,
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

                    $charId = strtoupper((string) Str::ulid());
                    $pack = $this->worldPacks?->getInternalWorldPack($cleanWorldId);
                    $raceData = RaceAttributeCalculator::findRaceData(
                        is_array($pack['races'] ?? null) ? $pack['races'] : [],
                        (string) ($visibility['race'] ?? '人類'),
                    );
                    $genPhys = RaceAttributeCalculator::generateForCharacter(
                        $raceData,
                        (string) ($visibility['gender'] ?? '未指定'),
                        (string) ($visibility['body_type'] ?? '一般體型'),
                        $charId,
                    );

                    $created = PlayerCharacter::query()->create([
                        'id' => $charId,
                        'user_sub' => $userSub,
                        'world_id' => $cleanWorldId,
                        'starting_location' => $startingLocation,
                        'pos_x' => $resolvedStart['pos_x'],
                        'pos_y' => $resolvedStart['pos_y'],
                        'pos_z' => $resolvedStart['pos_z'],
                        'last_heading' => 'north',
                        'travel_mode' => 'walk',
                        'name' => $policy['default_actor_label'],
                        'is_active' => $shouldActivate,
                        'appearance_template' => $appearanceTemplate,
                        'visual_seed' => self::deriveVisualSeed($charId),
                        'visibility_profile' => $visibility,
                        'identity_card' => $identityCard,
                        'starting_star_time' => $startTime,
                        'current_star_time' => $startTime,
                        'current_star_timestamp' => $startTs,
                        'birth_star_year' => $birth['birth_star_year'],
                        'birth_star_timestamp' => $birth['birth_star_timestamp'],
                        'age' => $age,
                        'adult_height_cm' => $genPhys['adult_height_cm'],
                        'adult_weight_kg' => $genPhys['adult_weight_kg'],
                        'natural_lifespan_years' => $genPhys['natural_lifespan_years'],
                        'base_attributes' => $genPhys['base_attributes'],
                        'appearance_profile' => $genPhys['appearance_profile'],
                        'suspected_fields' => [],
                        'card_history' => $history,
                    ]);

                    $this->seedInitialMutableAppearanceState($cleanWorldId, $charId, $startTime, $startTs, $genPhys['mutable_appearance']);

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
     * Resolve a player's suspected entry (keep or delete) or delete an active confirmed note
     * in private identity card sections (names, origins, titles, skills, passives, items).
     * Confirmed visible_equipment and all historical entries remain strictly read-only locked (403).
     *
     * @param  array{section: string, value: string, action: string}  $input
     * @return array<string, mixed>
     */
    public function resolveSuspectedEntry(string $userSub, string $characterId, array $input): array
    {
        $owned = $this->findOwnedCharacterOrFail($userSub, $characterId);
        $worldId = (string) ($owned->world_id ?: World::DEFAULT_WORLD_ID);

        $section = trim((string) ($input['section'] ?? ''));
        $rawValue = trim((string) ($input['value'] ?? ''));
        $action = trim((string) ($input['action'] ?? ''));
        $privateNoteSections = ['names', 'origins', 'titles', 'skills', 'passives', 'items'];
        $allowConfirmedDelete = $action === 'delete' && in_array($section, $privateNoteSections, true);

        $contract = $this->tracer->traceChild(
            'tidb.player_characters.resolve_suspected',
            ['db.system' => 'mysql', 'db.operation' => 'UPDATE', 'db.sql.table' => 'player_characters'],
            function () use ($userSub, $characterId, $worldId, $section, $rawValue, $action, $allowConfirmedDelete): array {
                return DB::transaction(function () use ($userSub, $characterId, $worldId, $section, $rawValue, $action, $allowConfirmedDelete): array {
                    $character = PlayerCharacter::query()
                        ->where('id', $characterId)
                        ->where('user_sub', $userSub)
                        ->lockForUpdate()
                        ->first();

                    if ($character === null) {
                        throw (new ModelNotFoundException)->setModel(PlayerCharacter::class, [$characterId]);
                    }

                    $vis = is_array($character->visibility_profile) ? $character->visibility_profile : [];
                    $card = is_array($character->identity_card) ? $character->identity_card : $this->defaultIdentityCard();
                    $suspectedFields = is_array($character->suspected_fields) ? $character->suspected_fields : [];
                    $history = is_array($character->card_history) ? $character->card_history : [];

                    $entries = $section === 'visible_equipment'
                        ? PlayerCharacter::normalizeEntryList($vis['visible_equipment'] ?? [])
                        : PlayerCharacter::normalizeEntryList($card[$section] ?? []);

                    $isEligible = static function (string $status) use ($allowConfirmedDelete): bool {
                        if ($status === PlayerCharacter::STATUS_SUSPECTED) {
                            return true;
                        }

                        return $allowConfirmedDelete && $status === PlayerCharacter::STATUS_CONFIRMED;
                    };

                    $targetLower = mb_strtolower($rawValue);
                    $matchIdx = null;
                    $lockedFound = false;

                    foreach ($entries as $idx => $entry) {
                        $entryVal = trim((string) ($entry['value'] ?? ''));
                        $entryStatus = (string) ($entry['status'] ?? '');
                        if ($entryVal === $rawValue && $isEligible($entryStatus)) {
                            $matchIdx = $idx;
                            break;
                        }
                    }
                    if ($matchIdx === null) {
                        foreach ($entries as $idx => $entry) {
                            $entryVal = trim((string) ($entry['value'] ?? ''));
                            if (mb_strtolower($entryVal) !== $targetLower) {
                                continue;
                            }
                            $entryStatus = (string) ($entry['status'] ?? '');
                            if ($isEligible($entryStatus)) {
                                $matchIdx = $idx;
                                break;
                            }
                            $lockedFound = true;
                        }
                    }

                    if ($matchIdx === null) {
                        if ($lockedFound) {
                            throw new SuspectedEntryResolutionException(
                                '公開外觀裝備與過往經歷受星歷時間軸唯讀保護，僅「疑似」項目或個人身份筆記中的誤判紀錄可進行刪除。',
                                'IDENTITY_CARD_LOCKED',
                                403,
                            );
                        }
                        throw new SuspectedEntryResolutionException(
                            '找不到對應的身份紀錄。',
                            'SUSPECTED_ENTRY_NOT_FOUND',
                            404,
                        );
                    }

                    $matchedValue = (string) $entries[$matchIdx]['value'];
                    $matchedLower = mb_strtolower($matchedValue);

                    $currentStarTime = is_array($character->current_star_time)
                        ? StarCalendar::normalize($character->current_star_time)
                        : StarCalendar::defaultStartTime();
                    $currentStarTs = $character->current_star_timestamp
                        ? (int) $character->current_star_timestamp
                        : StarCalendar::toTimestamp($currentStarTime);

                    $fieldAliases = match ($section) {
                        'names' => ['names', 'name'],
                        'origins' => ['origins', 'origin'],
                        'titles' => ['titles', 'title'],
                        'skills' => ['skills', 'skill'],
                        'passives' => ['passives', 'passive'],
                        'items' => ['items', 'item'],
                        default => [$section],
                    };

                    foreach ($fieldAliases as $aliasKey) {
                        if (! isset($suspectedFields[$aliasKey]) || ! is_array($suspectedFields[$aliasKey])) {
                            continue;
                        }
                        $filtered = array_values(array_filter(
                            $suspectedFields[$aliasKey],
                            static fn ($v): bool => mb_strtolower(trim((string) $v)) !== $matchedLower,
                        ));
                        if ($filtered === []) {
                            unset($suspectedFields[$aliasKey]);
                        } else {
                            $suspectedFields[$aliasKey] = $filtered;
                        }
                    }

                    if ($action === 'keep') {
                        $entries[$matchIdx]['status'] = PlayerCharacter::STATUS_CONFIRMED;
                        $history[] = [
                            'id' => strtoupper((string) Str::ulid()),
                            'field' => $section === 'names' ? 'name' : $section,
                            'value' => $matchedValue,
                            'star_time' => $currentStarTime,
                            'star_timestamp' => $currentStarTs,
                            'suspected' => false,
                            'action' => 'confirmed_by_player',
                            'source' => 'player_suspected_resolution',
                        ];
                    } else {
                        array_splice($entries, $matchIdx, 1);
                        $entries = array_values($entries);

                        $history = array_values(array_filter(
                            $history,
                            static function ($item) use ($fieldAliases, $matchedLower): bool {
                                if (! is_array($item)) {
                                    return true;
                                }
                                $hField = trim((string) ($item['field'] ?? ''));
                                $hVal = mb_strtolower(trim((string) ($item['value'] ?? '')));

                                return ! (in_array($hField, $fieldAliases, true) && $hVal === $matchedLower);
                            },
                        ));

                        if ($section === 'names' && mb_strtolower(trim((string) $character->name)) === $matchedLower) {
                            $policy = $this->resolveCreationPolicy($worldId);
                            $fallbackName = $policy['default_actor_label'];
                            foreach ($entries as $rem) {
                                if (($rem['status'] ?? '') === PlayerCharacter::STATUS_CONFIRMED && trim((string) ($rem['value'] ?? '')) !== '') {
                                    $fallbackName = trim((string) $rem['value']);
                                    break;
                                }
                            }
                            if ($fallbackName === $policy['default_actor_label']) {
                                foreach ($entries as $rem) {
                                    if (($rem['status'] ?? '') !== PlayerCharacter::STATUS_HISTORICAL && trim((string) ($rem['value'] ?? '')) !== '') {
                                        $fallbackName = trim((string) $rem['value']);
                                        break;
                                    }
                                }
                            }
                            $character->name = mb_substr($fallbackName, 0, 64);
                        }

                        // Precisely remove synchronized misjudgment records from npc_character_knowledge
                        $candidates = NpcCharacterKnowledge::query()
                            ->where('world_id', $worldId)
                            ->where('target_character_id', $characterId)
                            ->where(static function ($q): void {
                                $q->where('is_suspected', true)
                                    ->orWhere('fact_category', 'suspicion');
                            })
                            ->get(['id', 'fact_content']);

                        $deleteIds = [];
                        foreach ($candidates as $cand) {
                            if ($matchedValue !== '' && mb_stripos((string) $cand->fact_content, $matchedValue) !== false) {
                                $deleteIds[] = (string) $cand->id;
                            }
                        }
                        if ($deleteIds !== []) {
                            NpcCharacterKnowledge::query()->whereIn('id', $deleteIds)->delete();
                        }
                    }

                    if ($section === 'visible_equipment') {
                        $vis['visible_equipment'] = $entries;
                        $character->visibility_profile = $vis;
                    } else {
                        $card[$section] = $entries;
                        $character->identity_card = $card;
                    }

                    $character->suspected_fields = $suspectedFields;
                    $character->card_history = $history;
                    $character->save();

                    return $character->refresh()->toContractArray();
                });
            },
        );

        return $this->enrichCharactersWithAssets([$contract], $worldId)[0];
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
        $enriched = $this->economy !== null
            ? $this->economy->attachAssetsToCharacters($contracts, $worldId)
            : $contracts;

        $enriched = $this->attachAvatarsToCharacters($enriched);
        $enriched = $this->attachNarrativeAttributesToCharacters($enriched, $worldId);

        return $this->attachNarrativeImpressions($enriched, $worldId);
    }

    /**
     * Compute qualitative, zero-jargon read-only impression labels for the player's own card.
     * Numbers, percentages, and internal scores are strictly omitted.
     *
     * @param  list<array<string, mixed>>  $contracts
     * @return list<array<string, mixed>>
     */
    private function attachNarrativeImpressions(array $contracts, string $worldId): array
    {
        $pack = $this->worldPacks?->getInternalWorldPack($worldId);
        $races = is_array($pack['races'] ?? null) ? $pack['races'] : [];

        foreach ($contracts as &$c) {
            $vis = is_array($c['visibility_profile'] ?? null) ? $c['visibility_profile'] : [];
            $card = is_array($c['identity_card'] ?? null) ? $c['identity_card'] : [];
            $raceLabel = mb_strtolower(trim((string) ($vis['race'] ?? '')));
            $allureScore = 50;
            $presenceScore = 50;
            $threatScore = 45;
            foreach ($races as $r) {
                if (! is_array($r)) {
                    continue;
                }
                $rLabel = mb_strtolower(trim((string) ($r['label'] ?? '')));
                $rKey = mb_strtolower(trim((string) ($r['key'] ?? '')));
                if ($raceLabel !== '' && ($raceLabel === $rLabel || $raceLabel === $rKey)) {
                    $allureScore = (int) ($r['base_allure'] ?? $allureScore);
                    $presenceScore = (int) ($r['base_presence'] ?? $presenceScore);
                    $threatScore = (int) ($r['base_threat'] ?? $threatScore);
                    break;
                }
            }

            $tpl = mb_strtolower(trim((string) ($vis['appearance_template'] ?? ($c['appearance_template'] ?? ''))));
            $notes = mb_strtolower(trim((string) ($vis['appearance_notes'] ?? '').' '.(string) ($vis['appearance_notes_en'] ?? '')));
            $body = mb_strtolower(trim((string) ($vis['body_type'] ?? '')));

            if ($tpl === 'stunning' || str_contains($notes, '絕美') || str_contains($notes, '出眾容貌') || str_contains($notes, 'stunning')) {
                $allureScore += 18;
            } elseif (in_array($tpl, ['noble_refined', 'elegant'], true) || str_contains($notes, '貴氣') || str_contains($notes, '優雅') || str_contains($notes, 'refined')) {
                $allureScore += 9;
                $presenceScore += 8;
            } elseif (in_array($tpl, ['travel_worn', 'rugged_mercenary', 'rugged'], true)) {
                $allureScore -= 3;
            }

            if (str_contains($body, '壯碩') || str_contains($body, 'muscular') || str_contains($body, '高大結實') || str_contains($body, 'tall')) {
                $threatScore += 12;
            }

            $eqParts = [];
            foreach (is_array($vis['visible_equipment'] ?? null) ? $vis['visible_equipment'] : [] as $eq) {
                if (is_array($eq) && (($eq['status'] ?? '') !== 'historical') && ! empty($eq['value'])) {
                    $eqParts[] = mb_strtolower((string) $eq['value']);
                }
            }
            foreach (is_array($c['inventories'] ?? null) ? $c['inventories'] : [] as $inv) {
                if (is_array($inv) && (($inv['item_status'] ?? '') === 'equipped')) {
                    $eqParts[] = mb_strtolower((string) ($inv['display_name'] ?? $inv['original_name'] ?? ''));
                }
            }
            $eqText = implode(' ', $eqParts);

            if (preg_match('/劍|刀|斧|槍|弓|法杖|盔甲|板甲|sword|blade|axe|spear|bow|armor|plate/u', $eqText) === 1) {
                $threatScore += 18;
            }
            if (preg_match('/Silk|絲|禮服|紋章|金線|精緻|dress|robe|crest|silk/iu', $notes.' '.$eqText) === 1) {
                $presenceScore += 8;
            }
            foreach (is_array($card['titles'] ?? null) ? $card['titles'] : [] as $t) {
                if (is_array($t) && ($t['status'] ?? '') === 'confirmed') {
                    $presenceScore += 8;
                    break;
                }
            }

            $c['narrative_impressions'] = [
                'demeanor_note' => match (true) {
                    $allureScore >= 65 => 'striking',
                    $allureScore >= 55 => 'graceful',
                    in_array($tpl, ['travel_worn', 'traveler', 'rugged_mercenary', 'rugged'], true) => 'dusty',
                    default => 'subtle',
                },
                'bearing_note' => match (true) {
                    $presenceScore >= 64 => 'commanding',
                    $presenceScore >= 55 => 'dignified',
                    default => 'unassuming',
                },
                'martial_note' => match (true) {
                    $threatScore >= 68 => 'menacing',
                    $threatScore >= 55 => 'formidable',
                    default => 'harmless',
                },
            ];
        }
        unset($c);

        return $contracts;
    }

    /**
     * Attach causality-safe actor_avatars timeline (effective_star_timestamp <= current_star_timestamp)
     * and resolved avatar_url to each character contract.
     *
     * @param  list<array<string, mixed>>  $contracts
     * @return list<array<string, mixed>>
     */
    private function attachAvatarsToCharacters(array $contracts): array
    {
        if ($contracts === [] || ! Schema::hasTable('actor_avatars')) {
            return $contracts;
        }

        $ids = array_values(array_filter(array_map(
            static fn (array $c): string => (string) ($c['id'] ?? ''),
            $contracts,
        )));
        if ($ids === []) {
            return $contracts;
        }

        $rows = ActorAvatar::query()
            ->where('actor_type', ActorAvatar::ACTOR_TYPE_CHARACTER)
            ->whereIn('actor_id', $ids)
            ->orderBy('effective_star_timestamp')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        /** @var array<string, list<ActorAvatar>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row->actor_id][] = $row;
        }

        foreach ($contracts as &$c) {
            $cid = (string) ($c['id'] ?? '');
            $cap = isset($c['current_star_timestamp']) && (int) $c['current_star_timestamp'] > 0
                ? (int) $c['current_star_timestamp']
                : PHP_INT_MAX;
            $timeline = $grouped[$cid] ?? [];
            $safeTimeline = [];
            foreach ($timeline as $av) {
                if ((int) $av->effective_star_timestamp <= $cap) {
                    $safeTimeline[] = $av->toApiArray();
                }
            }
            $resolved = ActorAvatar::resolveUrlAt($timeline, $cap);
            if ($resolved !== null) {
                $c['avatar_url'] = $resolved;
            }
            $c['avatars'] = $safeTimeline;
        }
        unset($c);

        return $contracts;
    }

    /**
     * Seed the character's initial <= T mutable appearance traits (hair, facial hair, starting scars/tattoos)
     * into world_entity_states (Append-Only) so immutable seed prompt remains strictly clean (§12.5).
     *
     * @param  array{year: int, month: int, day: int, hour: int, minute: int}  $startTime
     * @param  array<string, mixed>  $mutable
     */
    private function seedInitialMutableAppearanceState(
        string $worldId,
        string $characterId,
        array $startTime,
        int $startTs,
        array $mutable,
    ): void {
        if ($mutable === [] || ! Schema::hasTable('world_entity_states')) {
            return;
        }

        WorldEntityState::query()->create([
            'id' => strtoupper((string) Str::ulid()),
            'world_id' => $worldId,
            'entity_type' => 'actor_appearance_state',
            'entity_id' => $characterId,
            'status' => 'active',
            'state_payload' => $mutable,
            'summary_en' => 'Initial appearance traits',
            'summary_original' => '初始外觀特徵',
            'source_locale' => 'zh-TW',
            'is_major_event' => false,
            'effective_star_time' => $startTime,
            'effective_star_timestamp' => $startTs,
            'causal_character_id' => $characterId,
        ]);
    }

    /**
     * Compute causality-safe (<= T) qualitative body stature & attribute tiers for the player's own read-only card.
     * Raw cm/kg/score numbers are strictly omitted per §12.4.
     *
     * @param  list<array<string, mixed>>  $contracts
     * @return list<array<string, mixed>>
     */
    private function attachNarrativeAttributesToCharacters(array $contracts, string $worldId): array
    {
        if ($contracts === []) {
            return $contracts;
        }

        $ids = array_values(array_filter(array_map(
            static fn (array $c): string => (string) ($c['id'] ?? ''),
            $contracts,
        )));
        if ($ids === []) {
            return $contracts;
        }

        $pack = $this->worldPacks?->getInternalWorldPack($worldId);
        $races = is_array($pack['races'] ?? null) ? $pack['races'] : [];

        $models = PlayerCharacter::query()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $timelineByChar = [];
        if (Schema::hasTable('world_entity_states')) {
            $states = WorldEntityState::query()
                ->where('world_id', $worldId)
                ->whereIn('entity_type', ['actor_training', 'actor_external_bonus', 'actor_appearance_state'])
                ->whereIn('entity_id', $ids)
                ->orderBy('effective_star_timestamp')
                ->orderBy('id')
                ->get();
            foreach ($states as $st) {
                $timelineByChar[(string) $st->entity_id][(string) $st->entity_type][] = [
                    'effective_star_timestamp' => (int) $st->effective_star_timestamp,
                    'state_payload' => is_array($st->state_payload) ? $st->state_payload : [],
                    'summary_original' => (string) ($st->summary_original ?? ''),
                ];
            }
        }

        foreach ($contracts as &$c) {
            $cid = (string) ($c['id'] ?? '');
            /** @var ?PlayerCharacter $model */
            $model = $models->get($cid);
            $vis = is_array($c['visibility_profile'] ?? null) ? $c['visibility_profile'] : [];
            $raceData = RaceAttributeCalculator::findRaceData($races, (string) ($vis['race'] ?? '人類'));
            $gender = (string) ($vis['gender'] ?? '未指定');
            $bodyType = (string) ($vis['body_type'] ?? '一般體型');

            $fallbackGen = RaceAttributeCalculator::generateForCharacter($raceData, $gender, $bodyType, $cid);
            $adultHeight = ($model?->adult_height_cm && $model->adult_height_cm > 0)
                ? (int) $model->adult_height_cm
                : $fallbackGen['adult_height_cm'];
            $adultWeight = ($model?->adult_weight_kg && $model->adult_weight_kg > 0)
                ? (int) $model->adult_weight_kg
                : $fallbackGen['adult_weight_kg'];
            $lifespan = ($model?->natural_lifespan_years && $model->natural_lifespan_years > 0)
                ? (int) $model->natural_lifespan_years
                : $fallbackGen['natural_lifespan_years'];
            $baseAttrs = is_array($model?->base_attributes) && $model->base_attributes !== []
                ? $model->base_attributes
                : $fallbackGen['base_attributes'];

            $asOfTs = (int) ($c['current_star_timestamp'] ?? 0);
            $birthTs = (int) ($c['birth_star_timestamp'] ?? 0);
            if ($asOfTs <= 0 && $model !== null) {
                $asOfTs = (int) ($model->current_star_timestamp ?? 0);
            }
            if ($birthTs === 0 && $model !== null) {
                $birthTs = (int) ($model->birth_star_timestamp ?? 0);
            }

            $charStates = $timelineByChar[$cid] ?? [];
            $trainingEntries = $charStates['actor_training'] ?? [];
            $externalEntries = $charStates['actor_external_bonus'] ?? [];
            $appEntries = $charStates['actor_appearance_state'] ?? [];

            $heightOverride = null;
            foreach ($trainingEntries as $te) {
                if ($asOfTs > 0 && (int) ($te['effective_star_timestamp'] ?? 0) > $asOfTs) {
                    continue;
                }
                if (isset($te['state_payload']['height_override_cm']) && (int) $te['state_payload']['height_override_cm'] > 0) {
                    $heightOverride = (int) $te['state_payload']['height_override_cm'];
                }
            }

            $phys = RaceAttributeCalculator::effectivePhysicalAt(
                $adultHeight,
                $adultWeight,
                $birthTs,
                $asOfTs,
                $lifespan,
                $heightOverride,
            );

            $agg = RaceAttributeCalculator::aggregateEffectiveAttributes(
                $baseAttrs,
                $trainingEntries,
                $externalEntries,
                $asOfTs,
            );

            $latestMutable = $fallbackGen['mutable_appearance'];
            foreach ($appEntries as $ae) {
                if ($asOfTs > 0 && (int) ($ae['effective_star_timestamp'] ?? 0) > $asOfTs) {
                    continue;
                }
                $payload = is_array($ae['state_payload'] ?? null) ? $ae['state_payload'] : [];
                if ($payload !== []) {
                    $latestMutable = array_merge($latestMutable, $payload);
                }
            }

            $c['narrative_attributes'] = RaceAttributeCalculator::buildNarrativeAttributes(
                $agg['effective'],
                $phys['height_cm'],
                $phys['weight_kg'],
                $raceData,
                $phys['age_years'],
                $phys['adult_age'],
                $bodyType,
                $latestMutable,
                $agg['active_external_labels'],
            );
        }
        unset($c);

        return $contracts;
    }

    /**
     * Compute a deterministic positive 31-bit visual seed from an actor ID (aligned with go-chat DeriveVisualSeed).
     */
    private static function deriveVisualSeed(string $actorId): int
    {
        $hash = hexdec(hash('fnv1a32', $actorId));
        $seed = ((int) $hash) & 0x7FFFFFFF;

        return $seed > 0 ? $seed : 104729;
    }

    private function createMinimalistStarter(string $userSub, string $worldId = World::DEFAULT_WORLD_ID): PlayerCharacter
    {
        $policy = $this->resolveCreationPolicy($worldId);
        $startTime = $policy['default_start_time'];
        $startTs = StarCalendar::toTimestamp($startTime);
        $age = $policy['default_age'];
        $birth = StarCalendar::deriveBirth($startTime, $age);

        $starterId = strtoupper((string) Str::ulid());
        $resolvedStart = $this->resolveStartingLocationWithPosition(null, $policy['world_id'], $startTs);
        $starterVis = $this->normalizeWhitelistedVisibility(
            ['appearance_template' => $policy['default_appearance_template']],
            $policy,
        );
        $pack = $this->worldPacks?->getInternalWorldPack($policy['world_id']);
        $raceData = RaceAttributeCalculator::findRaceData(
            is_array($pack['races'] ?? null) ? $pack['races'] : [],
            (string) ($starterVis['race'] ?? '人類'),
        );
        $genPhys = RaceAttributeCalculator::generateForCharacter(
            $raceData,
            (string) ($starterVis['gender'] ?? '未指定'),
            (string) ($starterVis['body_type'] ?? '一般體型'),
            $starterId,
        );

        $starter = PlayerCharacter::query()->create([
            'id' => $starterId,
            'user_sub' => $userSub,
            'world_id' => $policy['world_id'],
            'starting_location' => $resolvedStart['location'],
            'pos_x' => $resolvedStart['pos_x'],
            'pos_y' => $resolvedStart['pos_y'],
            'pos_z' => $resolvedStart['pos_z'],
            'last_heading' => 'north',
            'travel_mode' => 'walk',
            'name' => $policy['default_actor_label'],
            'is_active' => true,
            'appearance_template' => $policy['default_appearance_template'],
            'visual_seed' => self::deriveVisualSeed($starterId),
            'visibility_profile' => $starterVis,
            'identity_card' => $this->defaultIdentityCard($startTime, $policy['default_origin_label']),
            'starting_star_time' => $startTime,
            'current_star_time' => $startTime,
            'current_star_timestamp' => $startTs,
            'birth_star_year' => $birth['birth_star_year'],
            'birth_star_timestamp' => $birth['birth_star_timestamp'],
            'age' => $age,
            'adult_height_cm' => $genPhys['adult_height_cm'],
            'adult_weight_kg' => $genPhys['adult_weight_kg'],
            'natural_lifespan_years' => $genPhys['natural_lifespan_years'],
            'base_attributes' => $genPhys['base_attributes'],
            'appearance_profile' => $genPhys['appearance_profile'],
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

        $this->seedInitialMutableAppearanceState($policy['world_id'], $starterId, $startTime, $startTs, $genPhys['mutable_appearance']);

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

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    private function createCharacterFromPreview(
        string $userSub,
        array $input,
        array $policy,
        string $cleanWorldId,
        string $previewToken,
    ): array {
        $cacheKey = $this->previewCacheKey($userSub, $previewToken);
        $preview = Cache::get($cacheKey);
        if (! is_array($preview) || ($preview['world_id'] ?? '') !== $cleanWorldId) {
            throw ValidationException::withMessages([
                'preview_token' => ['這份旅人手札已隨風散佚，請重新整理筆墨預覽。'],
            ]);
        }

        return $this->tracer->traceChild(
            'tidb.player_characters.create_advanced',
            ['db.system' => 'mysql', 'db.operation' => 'INSERT', 'db.sql.table' => 'player_characters', 'world_id' => $cleanWorldId],
            function () use ($userSub, $input, $policy, $cleanWorldId, $preview, $cacheKey): array {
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
                $nowIso = Carbon::now('UTC')->toIso8601String();

                $characterName = trim((string) ($preview['character_name'] ?? ''));
                $storedName = $characterName !== '' ? $characterName : $policy['default_actor_label'];

                $equippedItems = is_array($preview['equipped_items'] ?? null) ? $preview['equipped_items'] : [];
                $carriedItems = is_array($preview['carried_items'] ?? null) ? $preview['carried_items'] : [];

                $visibleEquipment = [];
                foreach ($equippedItems as $eq) {
                    $label = trim((string) ($eq['name'] ?? ''));
                    if ($label !== '') {
                        $visibleEquipment[] = [
                            'value' => $label,
                            'status' => PlayerCharacter::STATUS_CONFIRMED,
                            'recorded_at' => $nowIso,
                            'recorded_star_time' => $startTime,
                            'note' => '創角初始行裝',
                        ];
                    }
                }

                $originLabel = trim((string) ($preview['origin_label'] ?? $policy['default_origin_label'])) ?: $policy['default_origin_label'];
                $originNote = trim((string) ($preview['origin_note'] ?? '')) ?: '初入世界的起始身分';

                $identityCard = [
                    'names' => $characterName !== '' ? [[
                        'value' => $characterName,
                        'status' => PlayerCharacter::STATUS_CONFIRMED,
                        'recorded_at' => $nowIso,
                        'recorded_star_time' => $startTime,
                        'note' => '創角自取本名（對 NPC 隱藏）',
                    ]] : [],
                    'origins' => [[
                        'value' => $originLabel,
                        'status' => PlayerCharacter::STATUS_CONFIRMED,
                        'recorded_at' => $nowIso,
                        'recorded_star_time' => $startTime,
                        'note' => $originNote,
                    ]],
                    'titles' => [],
                    'skills' => [],
                    'passives' => [],
                    'items' => array_values(array_filter(array_map(static fn (array $i): ?array => ! empty($i['name']) ? [
                        'value' => (string) $i['name'],
                        'status' => PlayerCharacter::STATUS_CONFIRMED,
                        'recorded_at' => $nowIso,
                        'recorded_star_time' => $startTime,
                        'note' => '隨身收納行囊',
                    ] : null, $carriedItems))),
                    'backstory' => '',
                ];

                $history = [[
                    'id' => strtoupper((string) Str::ulid()),
                    'field' => 'origin',
                    'value' => $originLabel,
                    'star_time' => $startTime,
                    'star_timestamp' => $startTs,
                    'suspected' => false,
                    'source' => 'character_creation',
                ]];

                if ($characterName !== '') {
                    $history[] = [
                        'id' => strtoupper((string) Str::ulid()),
                        'field' => 'name',
                        'value' => $characterName,
                        'star_time' => $startTime,
                        'star_timestamp' => $startTs,
                        'suspected' => false,
                        'source' => 'character_creation',
                    ];
                }

                foreach (is_array($preview['traits'] ?? null) ? $preview['traits'] : [] as $tr) {
                    if (! is_array($tr) || empty($tr['value'])) {
                        continue;
                    }
                    $section = ($tr['type'] ?? '') === 'skill' ? 'skills' : 'passives';
                    $identityCard[$section][] = [
                        'value' => (string) $tr['value'],
                        'status' => PlayerCharacter::STATUS_CONFIRMED,
                        'recorded_at' => $nowIso,
                        'recorded_star_time' => $startTime,
                        'note' => (string) ($tr['note'] ?? '創角初始背景特質'),
                    ];
                    $history[] = [
                        'id' => strtoupper((string) Str::ulid()),
                        'field' => $section,
                        'value' => (string) $tr['value'],
                        'star_time' => $startTime,
                        'star_timestamp' => $startTs,
                        'suspected' => false,
                        'source' => 'character_creation',
                    ];
                }

                $resolvedStart = $this->resolveStartingLocationWithPosition(
                    isset($input['starting_location']) && is_string($input['starting_location']) ? $input['starting_location'] : null,
                    $cleanWorldId,
                    $startTs,
                );
                $startingLocation = $resolvedStart['location'];

                $character = DB::transaction(function () use (
                    $userSub,
                    $cleanWorldId,
                    $startingLocation,
                    $resolvedStart,
                    $shouldActivate,
                    $storedName,
                    $preview,
                    $visibleEquipment,
                    $identityCard,
                    $startTime,
                    $startTs,
                    $birth,
                    $age,
                    $history,
                    $policy,
                    $equippedItems,
                    $carriedItems,
                ): PlayerCharacter {
                    $finalRace = (string) ($preview['race'] ?? $policy['races'][0]);
                    if (is_array($preview['custom_race'] ?? null) && $this->worldPacks !== null) {
                        $finalRace = $this->worldPacks->addRaceIdempotently($cleanWorldId, $preview['custom_race']);
                    }

                    if ($shouldActivate) {
                        PlayerCharacter::query()
                            ->where('user_sub', $userSub)
                            ->where('world_id', $cleanWorldId)
                            ->update(['is_active' => false]);
                    }

                    $visibility = [
                        'race' => $finalRace,
                        'gender' => (string) ($preview['gender'] ?? $policy['genders'][0]),
                        'body_type' => (string) ($preview['body_type'] ?? $policy['body_types'][0]),
                        'appearance_template' => 'custom',
                        'appearance_notes' => (string) ($preview['appearance_notes'] ?? $policy['default_appearance_notes']),
                        'appearance_notes_en' => (string) ($preview['appearance_notes_en'] ?? ''),
                        'appearance_translations' => is_array($preview['appearance_translations'] ?? null) ? $preview['appearance_translations'] : [],
                        'visible_equipment' => $visibleEquipment,
                    ];

                    $charId = strtoupper((string) Str::ulid());
                    $pack = $this->worldPacks?->getInternalWorldPack($cleanWorldId);
                    $raceData = is_array($preview['custom_race'] ?? null)
                        ? $preview['custom_race']
                        : RaceAttributeCalculator::findRaceData(
                            is_array($pack['races'] ?? null) ? $pack['races'] : [],
                            $finalRace,
                        );
                    $fallbackGen = RaceAttributeCalculator::generateForCharacter(
                        $raceData,
                        $visibility['gender'],
                        $visibility['body_type'],
                        $charId,
                    );
                    $adultHeightCm = (int) ($preview['adult_height_cm'] ?? $fallbackGen['adult_height_cm']);
                    $adultWeightCm = (int) ($preview['adult_weight_kg'] ?? $fallbackGen['adult_weight_kg']);
                    $lifespanYears = (int) ($preview['natural_lifespan_years'] ?? $fallbackGen['natural_lifespan_years']);
                    $baseAttributes = is_array($preview['base_attributes'] ?? null)
                        ? $preview['base_attributes']
                        : $fallbackGen['base_attributes'];
                    $appProfile = is_array($preview['appearance_profile'] ?? null)
                        ? $preview['appearance_profile']
                        : $fallbackGen['appearance_profile'];
                    $mutableApp = is_array($preview['mutable_appearance'] ?? null)
                        ? $preview['mutable_appearance']
                        : $fallbackGen['mutable_appearance'];

                    $created = PlayerCharacter::query()->create([
                        'id' => $charId,
                        'user_sub' => $userSub,
                        'world_id' => $cleanWorldId,
                        'starting_location' => $startingLocation,
                        'pos_x' => $resolvedStart['pos_x'],
                        'pos_y' => $resolvedStart['pos_y'],
                        'pos_z' => $resolvedStart['pos_z'],
                        'last_heading' => 'north',
                        'travel_mode' => 'walk',
                        'name' => $storedName,
                        'is_active' => $shouldActivate,
                        'appearance_template' => 'custom',
                        'visual_seed' => self::deriveVisualSeed($charId),
                        'visibility_profile' => $visibility,
                        'identity_card' => $identityCard,
                        'starting_star_time' => $startTime,
                        'current_star_time' => $startTime,
                        'current_star_timestamp' => $startTs,
                        'birth_star_year' => $birth['birth_star_year'],
                        'birth_star_timestamp' => $birth['birth_star_timestamp'],
                        'age' => $age,
                        'adult_height_cm' => $adultHeightCm,
                        'adult_weight_kg' => $adultWeightCm,
                        'natural_lifespan_years' => $lifespanYears,
                        'base_attributes' => $baseAttributes,
                        'appearance_profile' => $appProfile,
                        'suspected_fields' => [],
                        'card_history' => $history,
                    ]);

                    $this->seedInitialMutableAppearanceState($cleanWorldId, $charId, $startTime, $startTs, $mutableApp);

                    $this->economy?->provisionAdvancedStarterAssets(
                        $created,
                        $policy,
                        max(0, (int) ($preview['wallet_copper'] ?? 0)),
                        max(0, (int) ($preview['gold_bars'] ?? 0)),
                        is_array($preview['wealth_notes'] ?? null) ? $preview['wealth_notes'] : [],
                        $equippedItems,
                        $carriedItems,
                        $startTs,
                        (string) ($preview['locale'] ?? 'zh-TW'),
                    );

                    return $created;
                });

                Cache::forget($cacheKey);

                return $this->enrichCharactersWithAssets([$character->toContractArray()], $cleanWorldId)[0];
            },
        );
    }

    /**
     * @return array{location: string, pos_x: int, pos_y: int, pos_z: int}
     */
    private function resolveStartingLocationWithPosition(?string $raw, string $worldId, int $startTs): array
    {
        $pack = $this->worldPacks?->getInternalWorldPack($worldId);
        $defaultLocation = trim((string) ($pack['genre_rules']['default_scene']['location'] ?? '港邊酒館'));
        if ($defaultLocation === '') {
            $defaultLocation = '港邊酒館';
        }

        $candidate = trim((string) ($raw ?? ''));
        if ($candidate === '') {
            $candidate = $defaultLocation;
        }

        if ($this->containsForbiddenConcept($candidate, $pack)) {
            throw ValidationException::withMessages([
                'starting_location' => ['起始場景包含不符合當前世界觀的概念，請改用符合中世紀奇幻世界的地點名稱。'],
            ]);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('locations')) {
            $locations = \App\Modules\World\Models\Location::query()
                ->where('world_id', $worldId)
                ->get();

            $lower = mb_strtolower($candidate);
            foreach ($locations as $loc) {
                $matched = mb_strtolower((string) $loc->id) === $lower
                    || mb_strtolower((string) $loc->name) === $lower
                    || mb_strtolower((string) $loc->canonical_name) === $lower;
                if (! $matched) {
                    $aliases = is_array($loc->aliases) ? $loc->aliases : [];
                    foreach ($aliases as $alias) {
                        if (is_string($alias) && mb_strtolower(trim($alias)) === $lower) {
                            $matched = true;
                            break;
                        }
                    }
                }
                if (! $matched) {
                    continue;
                }

                $posX = (int) ($loc->center_x ?? 0);
                $posY = (int) ($loc->center_y ?? 0);
                $posZ = (int) ($loc->center_z ?? 0);
                $conStart = (int) ($loc->construction_start_star_timestamp ?? 0);
                $builtAt = (int) ($loc->built_at_star_timestamp ?? 0);

                if ($builtAt > 0 && $startTs < $builtAt) {
                    if ($startTs < $conStart) {
                        $clearingName = $loc->id === 'loc-harbor-tavern'
                            ? '港邊空地'
                            : trim((string) preg_replace('/(酒館|鐵匠鋪|魔法塔|農場)$/u', '', (string) $loc->name)).'空地';
                        if ($clearingName === '空地' || $clearingName === '') {
                            $clearingName = '港邊空地';
                        }

                        return [
                            'location' => $clearingName,
                            'pos_x' => $posX,
                            'pos_y' => $posY,
                            'pos_z' => $posZ,
                        ];
                    }
                }

                return [
                    'location' => (string) $loc->name,
                    'pos_x' => $posX,
                    'pos_y' => $posY,
                    'pos_z' => $posZ,
                ];
            }
        }

        return [
            'location' => mb_substr($candidate, 0, 120),
            'pos_x' => 0,
            'pos_y' => 0,
            'pos_z' => 0,
        ];
    }

    private function previewCacheKey(string $userSub, string $token): string
    {
        return "char_preview:{$userSub}:{$token}";
    }

    /**
     * @param  ?array<string, mixed>  $pack
     */
    private function containsForbiddenConcept(string $text, ?array $pack): bool
    {
        if (trim($text) === '' || ! is_array($pack)) {
            return false;
        }
        $forbidden = is_array($pack['genre_rules']['forbidden_concepts'] ?? null)
            ? $pack['genre_rules']['forbidden_concepts']
            : [];
        $lower = mb_strtolower($text);
        foreach ($forbidden as $kw) {
            if (! is_string($kw)) {
                continue;
            }
            $needle = mb_strtolower(trim($kw));
            if ($needle !== '' && str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  ?array<string, mixed>  $pack
     */
    private function isValidCustomRace(array $candidate, ?array $pack): bool
    {
        $key = mb_strtolower(trim((string) ($candidate['key'] ?? '')));
        $label = trim((string) ($candidate['label'] ?? ''));
        if ($key === '' || $label === '' || mb_strlen($label) > 24) {
            return false;
        }
        if ($this->containsForbiddenConcept($label.' '.(string) ($candidate['public_description'] ?? ''), $pack)) {
            return false;
        }
        foreach (['王子', '公主', '國王', '皇后', '失憶', '勇者', '魔王', 'prince', 'princess', 'amnesiac'] as $bad) {
            if (str_contains(mb_strtolower($label.' '.$key), $bad)) {
                return false;
            }
        }
        foreach (is_array($pack['races'] ?? null) ? $pack['races'] : [] as $race) {
            if (! is_array($race)) {
                continue;
            }
            $isNonPlayable = ($race['playable'] ?? true) === false || ($race['entity_kind'] ?? 'sentient') === 'creature';
            if (! $isNonPlayable) {
                continue;
            }
            $rKey = mb_strtolower(trim((string) ($race['key'] ?? '')));
            $rLabel = mb_strtolower(trim((string) ($race['label'] ?? '')));
            if ($key === $rKey || mb_strtolower($label) === $rLabel) {
                return false;
            }
        }

        return true;
    }
}
