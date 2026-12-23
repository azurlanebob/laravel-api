<?php

declare(strict_types=1);

namespace App\Modules\World\Http\Controllers;

use App\Modules\ChatHotPath\Support\SupportedLocales;
use App\Modules\Economy\Models\InventoryItem;
use App\Modules\PlayerIdentity\Support\StarCalendar;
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
        }

        $visualRow = null;
        if (Schema::hasTable('location_visuals')) {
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

        return response()->json([
            'data' => [
                'location' => $location->toPublicArray(),
                'status' => $stateRow ? (string) $stateRow->status : (string) ($location->default_status ?: 'intact'),
                'summary' => $stateRow ? $stateRow->resolveSummaryForLocale($locale) : '',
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
        $activeWeather = null;

        if (Schema::hasTable('world_entity_states')) {
            $query = WorldEntityState::query()
                ->where('world_id', $worldId)
                ->whereIn('entity_type', [WorldEntityState::ENTITY_LOCATION, WorldEntityState::ENTITY_LOCATION_WEATHER])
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
        $locTranslations = is_array($locArr['translations'] ?? null) ? $locArr['translations'] : [];
        $locArr['display_name'] = trim((string) ($locTranslations[$locale] ?? '')) ?: $locArr['name'];

        return response()->json([
            'data' => [
                'location' => $locArr,
                'active_weather' => $activeWeather,
                'timeline' => $events,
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
}
