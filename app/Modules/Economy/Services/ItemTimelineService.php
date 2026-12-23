<?php

declare(strict_types=1);

namespace App\Modules\Economy\Services;

use App\Modules\ChatHotPath\Support\SupportedLocales;
use App\Modules\Economy\Models\InventoryItem;
use App\Modules\Economy\Models\ItemTemplate;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\Location;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ItemTimelineService
{
    /**
     * Event title translations across all 11 supported locales (zero engineering jargon).
     *
     * @var array<string, array<string, string>>
     */
    private const array EVENT_LABELS = [
        'acquired' => [
            'en' => 'Obtained', 'zh-TW' => '初入行囊', 'zh-CN' => '初入行囊', 'ja' => '入手',
            'ko' => '획득', 'es' => 'Obtenido', 'pt-BR' => 'Obtido', 'fr' => 'Obtenu',
            'de' => 'Erhalten', 'ru' => 'Получено', 'id' => 'Diperoleh',
        ],
        'transferred' => [
            'en' => 'Changed Hands', 'zh-TW' => '轉手易主', 'zh-CN' => '转手易主', 'ja' => '譲渡',
            'ko' => '양도', 'es' => 'Entregado', 'pt-BR' => 'Entregue', 'fr' => 'Transmis',
            'de' => 'Übergeben', 'ru' => 'Передано', 'id' => 'Berpindah Tangan',
        ],
        'split_out' => [
            'en' => 'Portion Separated', 'zh-TW' => '分批留存', 'zh-CN' => '分批留存', 'ja' => '小分け',
            'ko' => '분할 보관', 'es' => 'Porción separada', 'pt-BR' => 'Porção separada', 'fr' => 'Lot séparé',
            'de' => 'Teil abgetrennt', 'ru' => 'Отделена часть', 'id' => 'Sebagian Dipisah',
        ],
        'used' => [
            'en' => 'Put to Use', 'zh-TW' => '佩戴啟用', 'zh-CN' => '佩戴启用', 'ja' => '使用・装備',
            'ko' => '사용 및 장착', 'es' => 'En uso', 'pt-BR' => 'Em uso', 'fr' => 'Utilisé',
            'de' => 'Verwendet', 'ru' => 'Использовано', 'id' => 'Digunakan',
        ],
        'consumed' => [
            'en' => 'Expended', 'zh-TW' => '耗盡消散', 'zh-CN' => '耗尽消散', 'ja' => '消費',
            'ko' => '소진', 'es' => 'Consumido', 'pt-BR' => 'Consumido', 'fr' => 'Consommé',
            'de' => 'Verbraucht', 'ru' => 'Израсходовано', 'id' => 'Habis Terpakai',
        ],
        'dropped' => [
            'en' => 'Left Behind', 'zh-TW' => '遺落於地', 'zh-CN' => '遗落于地', 'ja' => '置き去り',
            'ko' => '놓여짐', 'es' => 'Abandonado', 'pt-BR' => 'Deixado no chão', 'fr' => 'Abandonné au sol',
            'de' => 'Zurückgelassen', 'ru' => 'Оставлено на земле', 'id' => 'Ditinggalkan',
        ],
        'placed' => [
            'en' => 'Set in Place', 'zh-TW' => '安放留駐', 'zh-CN' => '安放留驻', 'ja' => '安置',
            'ko' => '배치됨', 'es' => 'Colocado', 'pt-BR' => 'Colocado', 'fr' => 'Déposé',
            'de' => 'Abgelegt', 'ru' => 'Размещено', 'id' => 'Diletakkan',
        ],
        'picked_up' => [
            'en' => 'Reclaimed', 'zh-TW' => '失而復得', 'zh-CN' => '失而复得', 'ja' => '回収',
            'ko' => '회수됨', 'es' => 'Recuperado', 'pt-BR' => 'Recuperado', 'fr' => 'Récupéré',
            'de' => 'Wiedererlangt', 'ru' => 'Подобрано', 'id' => 'Diambil Kembali',
        ],
        'weathered' => [
            'en' => 'Weathered by Elements', 'zh-TW' => '風霜侵蝕', 'zh-CN' => '风霜侵蚀', 'ja' => '風化',
            'ko' => '풍화됨', 'es' => 'Desgastado', 'pt-BR' => 'Desgastado', 'fr' => 'Érodé',
            'de' => 'Verwittert', 'ru' => 'Обветрено', 'id' => 'Lapuk Cuaca',
        ],
        'rusty' => [
            'en' => 'Rusted', 'zh-TW' => '鏽蝕斑駁', 'zh-CN' => '锈蚀斑驳', 'ja' => '錆びつき',
            'ko' => '녹슬음', 'es' => 'Oxidado', 'pt-BR' => 'Enferrujado', 'fr' => 'Rouillé',
            'de' => 'Verrostet', 'ru' => 'Заржавело', 'id' => 'Berkarat',
        ],
        'safekeeping' => [
            'en' => 'Taken for Safekeeping', 'zh-TW' => '代為收管', 'zh-CN' => '代为收管', 'ja' => '預かり保管',
            'ko' => '보관 처리', 'es' => 'Puesto bajo custodia', 'pt-BR' => 'Guardado em custódia', 'fr' => 'Mis en garde',
            'de' => 'Verwahrt', 'ru' => 'Передано на хранение', 'id' => 'Disimpan Penjaga',
        ],
        'stolen' => [
            'en' => 'Snatched Away', 'zh-TW' => '遭竊易主', 'zh-CN' => '遭窃易主', 'ja' => '盗難',
            'ko' => '도난당함', 'es' => 'Sustraído', 'pt-BR' => 'Furtado', 'fr' => 'Déroubé',
            'de' => 'Entwendet', 'ru' => 'Похищено', 'id' => 'Dicuri',
        ],
        'maintained' => [
            'en' => 'Carefully Maintained', 'zh-TW' => '細心保養', 'zh-CN' => '细心保养', 'ja' => '丁寧な手入れ',
            'ko' => '정성껏 관리됨', 'es' => 'Bien mantenido', 'pt-BR' => 'Bem conservado', 'fr' => 'Soigneusement entretenu',
            'de' => 'Sorgfältig gepflegt', 'ru' => 'Ухожено', 'id' => 'Dirawat Baik',
        ],
        'melted' => [
            'en' => 'Melted & Gone', 'zh-TW' => '入爐熔毀', 'zh-CN' => '入炉熔毁', 'ja' => '溶解消滅',
            'ko' => '용해 소멸', 'es' => 'Fundido para siempre', 'pt-BR' => 'Derretido para sempre', 'fr' => 'Fondu à jamais',
            'de' => 'Eingeschmolzen', 'ru' => 'Переплавлено', 'id' => 'Dilebur',
        ],
        'destroyed' => [
            'en' => 'Shattered', 'zh-TW' => '徹底毀壞', 'zh-CN' => '彻底毁坏', 'ja' => '破壊',
            'ko' => '파괴됨', 'es' => 'Destruido', 'pt-BR' => 'Destruído', 'fr' => 'Détruit',
            'de' => 'Zerstört', 'ru' => 'Уничтожено', 'id' => 'Hancur',
        ],
    ];

    /**
     * Build the read-only Star Calendar Provenance Timeline for a trackable item.
     * Enforces <= as_of_star_timestamp causality isolation when provided, and strips all
     * hidden NPC personality/thought/affinity metrics.
     *
     * @return ?array<string, mixed>
     */
    public function getItemTimeline(
        string $inventoryId,
        ?string $worldId = null,
        string $locale = 'en',
        ?int $asOfStarTs = null,
    ): ?array {
        if (! Schema::hasTable('inventories')) {
            return null;
        }

        $viewerLocale = SupportedLocales::normalize($locale);
        $query = InventoryItem::query()->where('id', $inventoryId);
        if ($worldId !== null && trim($worldId) !== '') {
            $query->where('world_id', trim($worldId));
        }

        $item = $query->first();
        if ($item === null) {
            return null;
        }

        if ($asOfStarTs !== null && (int) $item->acquired_star_timestamp > $asOfStarTs) {
            return null;
        }

        $resolvedWorldId = (string) ($item->world_id ?: World::DEFAULT_WORLD_ID);
        $template = ($item->template_id !== null && Schema::hasTable('item_templates'))
            ? ItemTemplate::query()->where('id', $item->template_id)->first()
            : null;

        $states = [];
        if (Schema::hasTable('world_entity_states')) {
            $stQuery = WorldEntityState::query()
                ->where('world_id', $resolvedWorldId)
                ->where('entity_type', WorldEntityState::ENTITY_ITEM)
                ->where('entity_id', $item->id);
            if ($asOfStarTs !== null) {
                $stQuery->where('effective_star_timestamp', '<=', $asOfStarTs);
            }
            $states = $stQuery
                ->orderBy('effective_star_timestamp')
                ->orderBy('id')
                ->get()
                ->all();
        }

        $holderIds = ['character' => [], 'npc' => [], 'location' => []];
        $holderIds[(string) $item->owner_type][(string) $item->owner_id] = true;
        foreach ($states as $st) {
            $payload = is_array($st->state_payload) ? $st->state_payload : [];
            foreach (['from_owner', 'to_owner', 'owner'] as $key) {
                if (is_array($payload[$key] ?? null)) {
                    $ot = (string) ($payload[$key]['owner_type'] ?? '');
                    $oid = (string) ($payload[$key]['owner_id'] ?? '');
                    if ($ot !== '' && $oid !== '' && isset($holderIds[$ot])) {
                        $holderIds[$ot][$oid] = true;
                    }
                }
            }
            if (! empty($payload['location_id'])) {
                $holderIds['location'][(string) $payload['location_id']] = true;
            }
        }

        $charLabels = $this->loadCharacterPublicLabels(array_keys($holderIds['character']));
        $npcLabels = $this->loadNpcPublicLabels(array_keys($holderIds['npc']), $viewerLocale);
        $locLabels = $this->loadLocationPublicLabels($resolvedWorldId, array_keys($holderIds['location']), $viewerLocale);

        $timelineEntries = [];
        foreach ($states as $st) {
            $payload = is_array($st->state_payload) ? $st->state_payload : [];
            $status = strtolower(trim((string) $st->status));
            $starTs = (int) ($st->effective_star_timestamp ?? 0);
            $locId = (string) ($payload['location_id'] ?? '');
            $locName = $locId !== '' ? ($locLabels[$locId] ?? ($payload['location_name'] ?? null)) : ($payload['location_name'] ?? null);

            $holderSummary = null;
            if (is_array($payload['to_owner'] ?? null)) {
                $holderSummary = $this->formatHolderLabel(
                    (string) ($payload['to_owner']['owner_type'] ?? ''),
                    (string) ($payload['to_owner']['owner_id'] ?? ''),
                    $charLabels,
                    $npcLabels,
                    $locLabels,
                    $viewerLocale,
                );
            } elseif (is_array($payload['owner'] ?? null)) {
                $holderSummary = $this->formatHolderLabel(
                    (string) ($payload['owner']['owner_type'] ?? ''),
                    (string) ($payload['owner']['owner_id'] ?? ''),
                    $charLabels,
                    $npcLabels,
                    $locLabels,
                    $viewerLocale,
                );
            }

            $narrative = $st->resolveSummaryForLocale($viewerLocale);
            if ($narrative === '') {
                $narrative = self::eventLabel($status, $viewerLocale);
            }

            $timelineEntries[] = [
                'id' => (string) $st->id,
                'event_type' => $status,
                'event_label' => self::eventLabel($status, $viewerLocale),
                'narrative' => $narrative,
                'star_timestamp' => $starTs,
                'star_time' => $starTs > 0 ? StarCalendar::fromTimestamp($starTs) : (is_array($st->effective_star_time) ? $st->effective_star_time : null),
                'location_name' => $locName !== null && trim((string) $locName) !== '' ? (string) $locName : null,
                'placement_label' => isset($payload['placement_state']) ? InventoryItem::placementLabel((string) $payload['placement_state'], $viewerLocale) : null,
                'holder_summary' => $holderSummary,
            ];
        }

        // Resolve causality-safe current holder & status at asOfStarTs
        $effectiveOwnerType = (string) $item->owner_type;
        $effectiveOwnerId = (string) $item->owner_id;
        $effectiveStatus = (string) $item->item_status;
        $effectivePlacement = $item->placement_state;
        $effectiveCondition = (int) $item->condition_score;
        $effectiveTerminatedTs = $item->terminated_star_timestamp !== null ? (int) $item->terminated_star_timestamp : null;

        if ($asOfStarTs !== null && $states !== []) {
            $last = $states[count($states) - 1];
            $lastPayload = is_array($last->state_payload) ? $last->state_payload : [];
            if (is_array($lastPayload['to_owner'] ?? null)) {
                $effectiveOwnerType = (string) ($lastPayload['to_owner']['owner_type'] ?? $effectiveOwnerType);
                $effectiveOwnerId = (string) ($lastPayload['to_owner']['owner_id'] ?? $effectiveOwnerId);
            } elseif (is_array($lastPayload['owner'] ?? null)) {
                $effectiveOwnerType = (string) ($lastPayload['owner']['owner_type'] ?? $effectiveOwnerType);
                $effectiveOwnerId = (string) ($lastPayload['owner']['owner_id'] ?? $effectiveOwnerId);
            }
            $effectiveStatus = (string) ($lastPayload['item_status'] ?? $last->status ?: $effectiveStatus);
            $effectivePlacement = isset($lastPayload['placement_state']) ? (string) $lastPayload['placement_state'] : null;
            if (isset($lastPayload['condition_score'])) {
                $effectiveCondition = (int) $lastPayload['condition_score'];
            }
            if ($effectiveTerminatedTs !== null && $effectiveTerminatedTs > $asOfStarTs) {
                $effectiveTerminatedTs = null;
            }
        }

        $itemContract = $item->toContractArray($template, $viewerLocale);
        $itemContract['item_status'] = $effectiveStatus;
        $itemContract['status_label'] = InventoryItem::statusLabel($effectiveStatus, $viewerLocale);
        $itemContract['placement_state'] = $effectivePlacement;
        $itemContract['placement_label'] = InventoryItem::placementLabel($effectivePlacement, $viewerLocale);
        $itemContract['condition_score'] = $effectiveCondition;
        $itemContract['terminated_star_timestamp'] = $effectiveTerminatedTs;
        $itemContract['is_terminated'] = $effectiveTerminatedTs !== null;

        $parentSources = $this->resolveParentSources($resolvedWorldId, $states, $viewerLocale, $asOfStarTs, 0, [(string) $item->id => true]);

        return [
            'data' => [
                'item' => $itemContract,
                'current_holder' => [
                    'owner_type' => $effectiveOwnerType,
                    'owner_id' => $effectiveOwnerId,
                    'label' => $this->formatHolderLabel($effectiveOwnerType, $effectiveOwnerId, $charLabels, $npcLabels, $locLabels, $viewerLocale),
                ],
                'parent_sources' => $parentSources,
                'timeline' => $timelineEntries,
            ],
            'meta' => [
                'world_id' => $resolvedWorldId,
                'inventory_id' => (string) $item->id,
                'locale' => $viewerLocale,
                'as_of_star_timestamp' => $asOfStarTs,
                'causality_filtered' => $asOfStarTs !== null,
                'total_events' => count($timelineEntries),
            ],
        ];
    }

    /**
     * @param  list<WorldEntityState>  $states
     * @param  array<string, bool>  $visited
     * @return list<array<string, mixed>>
     */
    private function resolveParentSources(
        string $worldId,
        array $states,
        string $locale,
        ?int $asOfStarTs,
        int $depth,
        array $visited,
    ): array {
        if ($depth >= 8 || $states === []) {
            return [];
        }

        $sources = [];
        foreach ($states as $st) {
            $payload = is_array($st->state_payload) ? $st->state_payload : [];
            $refs = [];
            if (is_array($payload['source_items'] ?? null)) {
                foreach ($payload['source_items'] as $src) {
                    if (is_array($src) && ! empty($src['inventory_id'])) {
                        $refs[] = [
                            'inventory_id' => (string) $src['inventory_id'],
                            'quantity' => (int) ($src['quantity'] ?? 1),
                        ];
                    }
                }
            } elseif (! empty($payload['parent_inventory_id'])) {
                $refs[] = [
                    'inventory_id' => (string) $payload['parent_inventory_id'],
                    'quantity' => (int) ($payload['split_quantity'] ?? 1),
                ];
            }

            foreach ($refs as $ref) {
                $pid = $ref['inventory_id'];
                if ($pid === '' || isset($visited[$pid])) {
                    continue;
                }
                $visited[$pid] = true;
                $parentItem = InventoryItem::query()->where('world_id', $worldId)->where('id', $pid)->first();
                if ($parentItem === null) {
                    continue;
                }
                if ($asOfStarTs !== null && (int) $parentItem->acquired_star_timestamp > $asOfStarTs) {
                    continue;
                }
                $parentStates = WorldEntityState::query()
                    ->where('world_id', $worldId)
                    ->where('entity_type', WorldEntityState::ENTITY_ITEM)
                    ->where('entity_id', $pid)
                    ->when($asOfStarTs !== null, static fn ($q) => $q->where('effective_star_timestamp', '<=', $asOfStarTs))
                    ->orderBy('effective_star_timestamp')
                    ->orderBy('id')
                    ->get()
                    ->all();

                $contract = $parentItem->toContractArray(null, $locale);
                $sources[] = [
                    'inventory_id' => $pid,
                    'display_name' => $contract['display_name'],
                    'quantity' => $ref['quantity'],
                    'acquired_star_timestamp' => (int) $parentItem->acquired_star_timestamp,
                    'parent_sources' => $this->resolveParentSources($worldId, $parentStates, $locale, $asOfStarTs, $depth + 1, $visited),
                ];
            }
        }

        return $sources;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function loadCharacterPublicLabels(array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('player_characters')) {
            return [];
        }

        return DB::table('player_characters')
            ->whereIn('id', $ids)
            ->pluck('name', 'id')
            ->map(static fn (mixed $v): string => trim((string) $v) !== '' ? trim((string) $v) : '無名旅人')
            ->all();
    }

    /**
     * Load strictly public-safe NPC names/appearance labels (NEVER exposing internal_thought,
     * 6D personality scores, affinity, surface_persona, persona_prompt, or hidden rpg_class).
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function loadNpcPublicLabels(array $ids, string $locale = 'en'): array
    {
        if ($ids === [] || ! Schema::hasTable('npcs')) {
            return [];
        }
        $viewerLocale = SupportedLocales::normalize($locale);
        $cols = ['id', 'name', 'appearance_summary'];
        if (Schema::hasColumn('npcs', 'canonical_name')) {
            $cols[] = 'canonical_name';
        }
        if (Schema::hasColumn('npcs', 'translations')) {
            $cols[] = 'translations';
        }

        return DB::table('npcs')
            ->whereIn('id', $ids)
            ->get($cols)
            ->mapWithKeys(static function (object $row) use ($viewerLocale): array {
                $translationsRaw = $row->translations ?? null;
                $translations = is_string($translationsRaw)
                    ? (json_decode($translationsRaw, true) ?: [])
                    : (is_array($translationsRaw) ? $translationsRaw : []);
                $canonical = trim((string) ($row->canonical_name ?? ''));
                $name = '';
                if (isset($translations[$viewerLocale]) && is_string($translations[$viewerLocale]) && trim($translations[$viewerLocale]) !== '') {
                    $name = trim($translations[$viewerLocale]);
                } elseif ($viewerLocale === 'en' && $canonical !== '') {
                    $name = $canonical;
                } else {
                    $name = trim((string) ($row->name ?? ''));
                }
                if ($name === '') {
                    $name = $canonical !== '' ? $canonical : trim((string) ($row->appearance_summary ?? '神秘旅人'));
                }

                return [(string) $row->id => $name];
            })
            ->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function loadLocationPublicLabels(string $worldId, array $ids, string $locale): array
    {
        if ($ids === [] || ! Schema::hasTable('locations')) {
            return [];
        }

        return Location::query()
            ->where('world_id', $worldId)
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(static function (Location $loc) use ($locale): array {
                $tr = is_array($loc->translations) ? $loc->translations : [];
                $label = trim((string) ($tr[$locale] ?? ''));
                if ($label === '') {
                    $label = trim((string) ($loc->name ?: $loc->canonical_name));
                }

                return [(string) $loc->id => $label];
            })
            ->all();
    }

    /**
     * @param  array<string, string>  $charLabels
     * @param  array<string, string>  $npcLabels
     * @param  array<string, string>  $locLabels
     */
    private function formatHolderLabel(
        string $ownerType,
        string $ownerId,
        array $charLabels,
        array $npcLabels,
        array $locLabels,
        string $locale,
    ): string {
        return match ($ownerType) {
            InventoryItem::OWNER_CHARACTER => $charLabels[$ownerId] ?? ($locale === 'en' ? 'Traveler' : '無名旅人'),
            InventoryItem::OWNER_NPC => $npcLabels[$ownerId] ?? ($locale === 'en' ? 'Unknown Figure' : '神秘人物'),
            InventoryItem::OWNER_LOCATION => $locLabels[$ownerId] ?? $ownerId,
            default => $ownerId,
        };
    }

    public static function eventLabel(string $eventType, string $locale = 'en'): string
    {
        $key = strtolower(trim($eventType));
        if (isset(self::EVENT_LABELS[$key][$locale])) {
            return self::EVENT_LABELS[$key][$locale];
        }

        return self::EVENT_LABELS[$key]['en'] ?? ucfirst(str_replace('_', ' ', $key));
    }
}
