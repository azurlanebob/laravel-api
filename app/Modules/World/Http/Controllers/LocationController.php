<?php

declare(strict_types=1);

namespace App\Modules\World\Http\Controllers;

use App\Modules\ChatHotPath\Support\SupportedLocales;
use App\Modules\Economy\Models\InventoryItem;
use App\Modules\PlayerIdentity\Models\Region;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use App\Modules\World\Models\Location;
use App\Modules\World\Models\LocationVisual;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class LocationController
{
    public function index(string $worldId): JsonResponse
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        if (! Schema::hasTable('locations')) {
            return response()->json(['data' => []]);
        }

        $locations = Location::query()
            ->where('world_id', $cleanWorldId)
            ->orderBy('is_dynamic')
            ->orderBy('id')
            ->get()
            ->map(static fn (Location $loc): array => $loc->toPublicArray())
            ->values()
            ->all();

        return response()->json(['data' => $locations]);
    }

    public function worldMap(Request $request, string $worldId): JsonResponse
    {
        $validated = $request->validate([
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'locale' => ['nullable', 'string', 'max:16'],
            'chunk_x' => ['nullable', 'integer'],
            'chunk_y' => ['nullable', 'integer'],
            'radius_chunks' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        $locale = SupportedLocales::normalize((string) ($validated['locale'] ?? 'en'));
        $asOfTs = array_key_exists('as_of_star_timestamp', $validated) && $validated['as_of_star_timestamp'] !== null
            ? (int) $validated['as_of_star_timestamp']
            : StarCalendar::toTimestamp(StarCalendar::defaultStartTime());

        if (! Schema::hasTable('locations')) {
            return response()->json([
                'data' => ['locations' => [], 'regions' => []],
                'meta' => [
                    'world_id' => $cleanWorldId,
                    'as_of_star_timestamp' => $asOfTs,
                    'locale' => $locale,
                ],
            ]);
        }

        $query = Location::query()
            ->where('world_id', $cleanWorldId)
            ->where('created_star_timestamp', '<=', $asOfTs);

        if (isset($validated['chunk_x'], $validated['chunk_y'])) {
            $cx = (int) $validated['chunk_x'];
            $cy = (int) $validated['chunk_y'];
            $radius = isset($validated['radius_chunks']) ? (int) $validated['radius_chunks'] : 5;
            $query->whereBetween('chunk_x', [$cx - $radius, $cx + $radius])
                ->whereBetween('chunk_y', [$cy - $radius, $cy + $radius]);
        }

        $rows = $query->orderBy('is_dynamic')->orderBy('id')->get();
        $locationIds = $rows->pluck('id')->all();

        $latestLocationStates = [];
        $latestTenancies = [];
        if ($locationIds !== [] && Schema::hasTable('world_entity_states')) {
            $stateRows = WorldEntityState::query()
                ->where('world_id', $cleanWorldId)
                ->whereIn('entity_type', [WorldEntityState::ENTITY_LOCATION, WorldEntityState::ENTITY_LOCATION_TENANCY])
                ->whereIn('entity_id', $locationIds)
                ->where('effective_star_timestamp', '<=', $asOfTs)
                ->orderBy('effective_star_timestamp')
                ->orderBy('id')
                ->get();

            foreach ($stateRows as $st) {
                if ($st->entity_type === WorldEntityState::ENTITY_LOCATION) {
                    $latestLocationStates[(string) $st->entity_id] = $st;
                } elseif ($st->entity_type === WorldEntityState::ENTITY_LOCATION_TENANCY) {
                    $latestTenancies[(string) $st->entity_id] = $st;
                }
            }
        }

        $viewerSub = null;
        try {
            $viewerSub = app(UserContextResolver::class)->resolve($request)?->sub;
        } catch (\Throwable) {
            $viewerSub = null;
        }

        $mapLocations = [];
        foreach ($rows as $loc) {
            $conStart = (int) ($loc->construction_start_star_timestamp ?? 0);
            $builtAt = (int) ($loc->built_at_star_timestamp ?? 0);
            if ($conStart > 0 && $asOfTs < $conStart) {
                continue;
            }
            if ($conStart === 0 && $builtAt > 0 && $asOfTs < $builtAt) {
                continue;
            }

            $item = $loc->toPublicArray();
            $item['can_edit'] = $viewerSub !== null
                && $viewerSub !== ''
                && $loc->created_by_user_sub !== null
                && (string) $loc->created_by_user_sub === $viewerSub;
            $lifecycleStatus = 'natural';
            if ($builtAt > 0) {
                $lifecycleStatus = $asOfTs < $builtAt ? 'under_construction' : 'built';
            }

            if ($lifecycleStatus === 'under_construction') {
                $item['status'] = 'under_construction';
                $item['map_icon'] = '🚧';
            } else {
                $st = $latestLocationStates[(string) $loc->id] ?? null;
                $item['status'] = $st ? (string) $st->status : (string) ($loc->default_status ?: 'intact');
                $tenancy = $latestTenancies[(string) $loc->id] ?? null;
                if ($tenancy !== null) {
                    $item = $this->applyTenancyProjection($item, $tenancy);
                }
            }

            $item['lifecycle_status'] = $lifecycleStatus;
            $item['display_name'] = $this->resolveTranslatedValue($item['translations'] ?? [], $locale, (string) $item['name']);
            $item['display_subtitle'] = $item['subtitle'] !== null
                ? $this->resolveTranslatedValue($item['subtitle_translations'] ?? [], $locale, (string) $item['subtitle'])
                : null;
            $mapLocations[] = $item;
        }

        $regions = Schema::hasTable('regions')
            ? Region::query()
                ->where('world_id', $cleanWorldId)
                ->where(static function ($q) use ($asOfTs): void {
                    $q->whereNull('created_star_timestamp')
                        ->orWhere('created_star_timestamp', '<=', $asOfTs);
                })
                ->orderBy('id')
                ->get()
                ->map(static fn (Region $r): array => $r->toContractArray())
                ->values()
                ->all()
            : [];

        return response()->json([
            'data' => [
                'locations' => $mapLocations,
                'regions' => $regions,
            ],
            'meta' => [
                'world_id' => $cleanWorldId,
                'as_of_star_timestamp' => $asOfTs,
                'locale' => $locale,
                'total_locations' => count($mapLocations),
            ],
        ]);
    }

    public function state(Request $request, string $locationId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'locale' => ['nullable', 'string', 'max:16'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $asOfTs = isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : 0;
        $locale = SupportedLocales::normalize((string) ($validated['locale'] ?? 'en'));

        $location = Schema::hasTable('locations')
            ? Location::query()->where('world_id', $worldId)->where('id', $locationId)->first()
            : null;
        if ($location === null) {
            return response()->json([
                'message' => 'Location not found.',
                'code' => 'LOCATION_NOT_FOUND',
            ], 404);
        }

        $stateRow = null;
        $tenancyRow = null;
        if (Schema::hasTable('world_entity_states')) {
            $query = WorldEntityState::query()
                ->where('world_id', $worldId)
                ->where('entity_type', WorldEntityState::ENTITY_LOCATION)
                ->where('entity_id', $location->id);
            if ($asOfTs > 0) {
                $query->where('effective_star_timestamp', '<=', $asOfTs);
            } else {
                $query->where('effective_star_timestamp', '<=', 0);
            }
            $stateRow = $query->orderByDesc('effective_star_timestamp')->orderByDesc('id')->first();

            $tQuery = WorldEntityState::query()
                ->where('world_id', $worldId)
                ->where('entity_type', WorldEntityState::ENTITY_LOCATION_TENANCY)
                ->where('entity_id', $location->id)
                ->where('effective_star_timestamp', '<=', max(0, $asOfTs));
            $tenancyRow = $tQuery->orderByDesc('effective_star_timestamp')->orderByDesc('id')->first();
        }

        $conStart = (int) ($location->construction_start_star_timestamp ?? 0);
        $builtAt = (int) ($location->built_at_star_timestamp ?? 0);
        $lifecycleStatus = 'natural';
        if ($builtAt > 0) {
            if ($asOfTs < $conStart) {
                $lifecycleStatus = 'not_built';
            } elseif ($asOfTs < $builtAt) {
                $lifecycleStatus = 'under_construction';
            } else {
                $lifecycleStatus = 'built';
            }
        }

        $visualRow = null;
        if ($lifecycleStatus !== 'not_built' && Schema::hasTable('location_visuals')) {
            $vQuery = LocationVisual::query()
                ->where('world_id', $worldId)
                ->where('location_id', $location->id);
            if ($asOfTs > 0) {
                $vQuery->where('effective_star_timestamp', '<=', $asOfTs);
            } else {
                $vQuery->where('effective_star_timestamp', '<=', 0);
            }
            $visualRow = $vQuery->orderByDesc('effective_star_timestamp')->orderByDesc('id')->first();
        }

        $visibleObjects = [];
        if (Schema::hasTable('inventories')) {
            $invQuery = InventoryItem::query()
                ->where('world_id', $worldId)
                ->where('owner_type', InventoryItem::OWNER_LOCATION)
                ->where('owner_id', $location->id)
                ->whereNull('terminated_star_timestamp')
                ->where(static function ($q): void {
                    $q->whereNull('placement_state')->orWhere('placement_state', '!=', 'hidden');
                });
            if ($asOfTs > 0) {
                $invQuery->where(static function ($q) use ($asOfTs): void {
                    $q->whereNull('dropped_at_star_timestamp')
                        ->orWhere('dropped_at_star_timestamp', '<=', $asOfTs);
                });
            }
            $visibleObjects = $invQuery
                ->orderByDesc('dropped_at_star_timestamp')
                ->limit(5)
                ->get()
                ->map(static fn (InventoryItem $item): array => [
                    'id' => (string) $item->id,
                    'entity_type' => 'item',
                    'name' => (string) ($item->custom_name ?: $item->original_name ?: ''),
                    'translations' => is_array($item->translations) ? $item->translations : [],
                    'status' => (string) ($item->item_status ?: 'intact'),
                    'placement_state' => $item->placement_state,
                    'effective_star_timestamp' => (int) ($item->dropped_at_star_timestamp ?? $item->acquired_star_timestamp ?? 0),
                ])
                ->values()
                ->all();
        }

        $locArr = $location->toPublicArray();
        try {
            $viewerSub = app(UserContextResolver::class)->resolve($request)?->sub;
        } catch (\Throwable) {
            $viewerSub = null;
        }
        $locArr['can_edit'] = $viewerSub !== null
            && $viewerSub !== ''
            && $location->created_by_user_sub !== null
            && (string) $location->created_by_user_sub === $viewerSub;
        if ($lifecycleStatus === 'not_built') {
            $resolvedStatus = 'not_built';
            $resolvedSummary = '';
        } elseif ($lifecycleStatus === 'under_construction') {
            $resolvedStatus = 'under_construction';
            $resolvedSummary = '';
            $locArr['map_icon'] = '🚧';
        } else {
            $resolvedStatus = $stateRow ? (string) $stateRow->status : (string) ($location->default_status ?: 'intact');
            $resolvedSummary = $stateRow ? $stateRow->resolveSummaryForLocale($locale) : '';
            if ($tenancyRow !== null) {
                $locArr = $this->applyTenancyProjection($locArr, $tenancyRow);
            }
        }

        return response()->json([
            'data' => [
                'location' => $locArr,
                'lifecycle_status' => $lifecycleStatus,
                'status' => $resolvedStatus,
                'summary' => $resolvedSummary,
                'visual_url' => $visualRow ? (string) $visualRow->image_url : null,
                'visible_objects' => $visibleObjects,
                'state' => $stateRow?->toPublicArray($locale),
            ],
            'meta' => [
                'world_id' => $worldId,
                'location_id' => $location->id,
                'as_of_star_timestamp' => $asOfTs,
                'locale' => $locale,
            ],
        ]);
    }

    public function visuals(Request $request, string $locationId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $asOfTs = isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : 0;

        if (! Schema::hasTable('location_visuals')) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'world_id' => $worldId,
                    'location_id' => $locationId,
                    'as_of_star_timestamp' => $asOfTs,
                    'active_visual_url' => null,
                ],
            ]);
        }

        $rows = LocationVisual::query()
            ->where('world_id', $worldId)
            ->where('location_id', $locationId)
            ->where('effective_star_timestamp', '<=', $asOfTs)
            ->orderBy('effective_star_timestamp')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $visuals = $rows->map(static fn (LocationVisual $row): array => $row->toApiArray())->values()->all();
        $activeUrl = $visuals !== [] ? $visuals[count($visuals) - 1]['image_url'] : null;

        return response()->json([
            'data' => $visuals,
            'meta' => [
                'world_id' => $worldId,
                'location_id' => $locationId,
                'as_of_star_timestamp' => $asOfTs,
                'active_visual_url' => $activeUrl,
            ],
        ]);
    }

    public function timeline(Request $request, string $locationId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'locale' => ['nullable', 'string', 'max:16'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $locale = SupportedLocales::normalize((string) ($validated['locale'] ?? 'en'));
        $asOfTs = array_key_exists('as_of_star_timestamp', $validated) && $validated['as_of_star_timestamp'] !== null
            ? (int) $validated['as_of_star_timestamp']
            : null;

        $location = Schema::hasTable('locations')
            ? Location::query()->where('world_id', $worldId)->where('id', $locationId)->first()
            : null;
        if ($location === null) {
            return response()->json([
                'message' => 'Location not found.',
                'code' => 'LOCATION_NOT_FOUND',
            ], 404);
        }

        $events = [];
        $tenancies = [];
        $activeWeather = null;

        if (Schema::hasTable('world_entity_states')) {
            $query = WorldEntityState::query()
                ->where('world_id', $worldId)
                ->whereIn('entity_type', [
                    WorldEntityState::ENTITY_LOCATION,
                    WorldEntityState::ENTITY_LOCATION_WEATHER,
                    WorldEntityState::ENTITY_LOCATION_TENANCY,
                ])
                ->where('entity_id', $location->id);
            if ($asOfTs !== null) {
                $query->where('effective_star_timestamp', '<=', $asOfTs);
            }
            $rows = $query
                ->orderBy('effective_star_timestamp')
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $payload = is_array($row->state_payload) ? $row->state_payload : [];
                $starTs = (int) ($row->effective_star_timestamp ?? 0);
                if ($row->entity_type === WorldEntityState::ENTITY_LOCATION_TENANCY) {
                    $tenancies[] = [
                        'id' => (string) $row->id,
                        'status' => (string) $row->status,
                        'business_type' => (string) ($payload['business_type'] ?? ''),
                        'name' => (string) ($payload['name'] ?? ''),
                        'canonical_name' => (string) ($payload['canonical_name'] ?? ''),
                        'translations' => is_array($payload['translations'] ?? null) ? $payload['translations'] : [],
                        'map_icon' => (string) ($payload['map_icon'] ?? ''),
                        'prep_days' => (int) ($payload['prep_days'] ?? 0),
                        'summary' => $row->resolveSummaryForLocale($locale),
                        'star_timestamp' => $starTs,
                        'star_time' => $starTs > 0 ? StarCalendar::fromTimestamp($starTs) : (is_array($row->effective_star_time) ? $row->effective_star_time : null),
                    ];
                    continue;
                }

                $entry = [
                    'id' => (string) $row->id,
                    'category' => $row->entity_type === WorldEntityState::ENTITY_LOCATION_WEATHER ? 'weather' : 'structure',
                    'status' => (string) $row->status,
                    'summary' => $row->resolveSummaryForLocale($locale),
                    'is_major_event' => (bool) $row->is_major_event,
                    'star_timestamp' => $starTs,
                    'star_time' => $starTs > 0 ? StarCalendar::fromTimestamp($starTs) : (is_array($row->effective_star_time) ? $row->effective_star_time : null),
                ];

                if ($row->entity_type === WorldEntityState::ENTITY_LOCATION_WEATHER) {
                    $wTrans = is_array($payload['weather_translations'] ?? null) ? $payload['weather_translations'] : [];
                    $wLabel = trim((string) ($wTrans[$locale] ?? ($payload['weather'] ?? $row->status)));
                    $duration = (int) ($payload['duration_minutes'] ?? 0);
                    $endsAt = (int) ($payload['ends_at_star_timestamp'] ?? 0);
                    $isActive = $asOfTs !== null && $endsAt > 0
                        ? ($starTs <= $asOfTs && $asOfTs <= $endsAt)
                        : false;

                    $entry['weather_key'] = (string) ($payload['weather_key'] ?? $row->status);
                    $entry['weather_label'] = $wLabel;
                    $entry['duration_minutes'] = $duration > 0 ? $duration : null;
                    $entry['ends_at_star_timestamp'] = $endsAt > 0 ? $endsAt : null;
                    $entry['ends_at_star_time'] = $endsAt > 0 ? StarCalendar::fromTimestamp($endsAt) : null;
                    $entry['is_active'] = $isActive;

                    if ($isActive || ($asOfTs === null && $endsAt > 0)) {
                        $activeWeather = [
                            'weather_key' => $entry['weather_key'],
                            'weather_label' => $wLabel,
                            'started_at_star_timestamp' => $starTs,
                            'ends_at_star_timestamp' => $endsAt,
                            'ends_at_star_time' => $entry['ends_at_star_time'],
                            'duration_minutes' => $entry['duration_minutes'],
                        ];
                    }
                }

                $events[] = $entry;
            }
        }

        $visuals = [];
        if (Schema::hasTable('location_visuals')) {
            $vQuery = LocationVisual::query()
                ->where('world_id', $worldId)
                ->where('location_id', $location->id);
            if ($asOfTs !== null) {
                $vQuery->where('effective_star_timestamp', '<=', $asOfTs);
            }
            $visuals = $vQuery
                ->orderBy('effective_star_timestamp')
                ->orderBy('id')
                ->get()
                ->map(static fn (LocationVisual $v): array => $v->toApiArray())
                ->values()
                ->all();
        }

        $locArr = $location->toPublicArray();
        try {
            $viewerSub = app(UserContextResolver::class)->resolve($request)?->sub;
        } catch (\Throwable) {
            $viewerSub = null;
        }
        $locArr['can_edit'] = $viewerSub !== null
            && $viewerSub !== ''
            && $location->created_by_user_sub !== null
            && (string) $location->created_by_user_sub === $viewerSub;
        $locTranslations = is_array($locArr['translations'] ?? null) ? $locArr['translations'] : [];
        $locArr['display_name'] = trim((string) ($locTranslations[$locale] ?? '')) ?: $locArr['name'];

        return response()->json([
            'data' => [
                'location' => $locArr,
                'active_weather' => $activeWeather,
                'timeline' => $events,
                'tenancies' => $tenancies,
                'visuals' => $visuals,
            ],
            'meta' => [
                'world_id' => $worldId,
                'location_id' => $location->id,
                'locale' => $locale,
                'as_of_star_timestamp' => $asOfTs,
                'causality_filtered' => $asOfTs !== null,
                'total_events' => count($events),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $locArr
     * @return array<string, mixed>
     */
    private function applyTenancyProjection(array $locArr, WorldEntityState $tenancy): array
    {
        $payload = is_array($tenancy->state_payload) ? $tenancy->state_payload : [];
        if (isset($payload['name']) && trim((string) $payload['name']) !== '') {
            $locArr['name'] = trim((string) $payload['name']);
        }
        if (isset($payload['canonical_name']) && trim((string) $payload['canonical_name']) !== '') {
            $locArr['canonical_name'] = trim((string) $payload['canonical_name']);
        }
        if (isset($payload['translations']) && is_array($payload['translations'])) {
            $locArr['translations'] = $payload['translations'];
        }
        if (isset($payload['map_icon']) && trim((string) $payload['map_icon']) !== '') {
            $locArr['map_icon'] = trim((string) $payload['map_icon']);
        }
        if (isset($payload['business_type']) && trim((string) $payload['business_type']) !== '') {
            $locArr['business_type'] = trim((string) $payload['business_type']);
        }
        if (isset($payload['environment_type']) && trim((string) $payload['environment_type']) !== '') {
            $locArr['environment_type'] = trim((string) $payload['environment_type']);
        }

        return $locArr;
    }

    /**
     * @param  array<string, mixed>  $translations
     */
    private function resolveTranslatedValue(array $translations, string $locale, string $fallback): string
    {
        $direct = trim((string) ($translations[$locale] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $en = trim((string) ($translations['en'] ?? ''));
        if ($locale === 'en' && $en !== '') {
            return $en;
        }

        return $fallback;
    }
}
