<?php

declare(strict_types=1);

namespace App\Modules\World\Services;

use App\Modules\World\Models\World;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class WorldPackService
{
    private const int CACHE_TTL_SECONDS = 300;

    public function __construct(
        private readonly CacheRepository $cache,
    ) {}

    /**
     * List all active worlds using the publicly safe projection.
     *
     * @return list<array<string, mixed>>
     */
    public function listPublicWorlds(): array
    {
        return World::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(static fn (World $w): array => $w->toPublicArray())
            ->values()
            ->all();
    }

    /**
     * Fetch a single active world's public projection.
     *
     * @return ?array<string, mixed>
     */
    public function getPublicWorld(string $worldId): ?array
    {
        $world = $this->findActiveWorld($worldId);

        return $world?->toPublicArray();
    }

    public function findActiveWorld(string $worldId): ?World
    {
        $cleanId = trim($worldId);
        if ($cleanId === '') {
            $cleanId = World::DEFAULT_WORLD_ID;
        }

        return World::query()
            ->where('id', $cleanId)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Fetch the full internal WorldPack (with cache read-through).
     *
     * @return ?array<string, mixed>
     */
    public function getInternalWorldPack(string $worldId): ?array
    {
        $cleanId = trim($worldId);
        if ($cleanId === '') {
            $cleanId = World::DEFAULT_WORLD_ID;
        }

        try {
            $cached = $this->cache->get($this->laravelCacheKey($cleanId));
            if (is_array($cached) && ($cached['id'] ?? '') === $cleanId) {
                return $cached;
            }
        } catch (Throwable $e) {
            Log::warning('worldpack.cache_read_failed', ['world_id' => $cleanId, 'error' => $e->getMessage()]);
        }

        $world = World::query()->where('id', $cleanId)->first();
        if ($world === null) {
            return null;
        }

        $payload = $world->toInternalArray();
        $this->writeCache($cleanId, $payload);

        return $payload;
    }

    /**
     * Create or update a WorldPack and synchronously refresh/invalidate shared Redis cache.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upsertWorldPack(string $worldId, array $data): array
    {
        $cleanId = trim($worldId);
        $existing = World::query()->where('id', $cleanId)->first();

        $attrs = [
            'name' => (string) ($data['name'] ?? $existing?->name ?? $cleanId),
            'display_name' => (string) ($data['display_name'] ?? $data['name'] ?? $existing?->display_name ?? $cleanId),
            'slug' => (string) ($data['slug'] ?? $existing?->slug ?? $cleanId),
            'genre' => (string) ($data['genre'] ?? $existing?->genre ?? 'custom'),
            'description' => array_key_exists('description', $data)
                ? ($data['description'] !== null ? (string) $data['description'] : null)
                : $existing?->description,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : ($existing?->is_active ?? true),
            'default_locale' => (string) ($data['default_locale'] ?? $existing?->default_locale ?? 'en'),
            'localization_tone_prompt' => array_key_exists('localization_tone_prompt', $data)
                ? (string) $data['localization_tone_prompt']
                : ($existing?->localization_tone_prompt ?? ''),
            'default_actor_label' => (string) ($data['default_actor_label'] ?? $existing?->default_actor_label ?? '無名旅人'),
            'default_actor_label_en' => (string) ($data['default_actor_label_en'] ?? $existing?->default_actor_label_en ?? 'Nameless Traveler'),
            'default_origin_label' => (string) ($data['default_origin_label'] ?? $existing?->default_origin_label ?? '旅人'),
            'default_origin_label_en' => (string) ($data['default_origin_label_en'] ?? $existing?->default_origin_label_en ?? 'Traveler'),
            'default_room_id' => (string) ($data['default_room_id'] ?? $existing?->default_room_id ?? 'tavern-1'),
            'genre_rules' => is_array($data['genre_rules'] ?? null) ? $data['genre_rules'] : ($existing?->genre_rules ?? []),
            'calendar_config' => is_array($data['calendar_config'] ?? null) ? $data['calendar_config'] : ($existing?->calendar_config ?? []),
            'races' => is_array($data['races'] ?? null) ? $data['races'] : ($existing?->races ?? []),
            'occupation_baselines' => is_array($data['occupation_baselines'] ?? null) ? $data['occupation_baselines'] : ($existing?->occupation_baselines ?? []),
            'starting_character_policy' => is_array($data['starting_character_policy'] ?? null) ? $data['starting_character_policy'] : ($existing?->starting_character_policy ?? []),
            'visual_pipeline' => is_array($data['visual_pipeline'] ?? null) ? $data['visual_pipeline'] : ($existing?->visual_pipeline ?? []),
        ];

        $world = World::query()->updateOrCreate(['id' => $cleanId], $attrs);
        $payload = $world->refresh()->toInternalArray();
        $this->invalidateCache($cleanId);
        $this->writeCache($cleanId, $payload);

        return $payload;
    }

    public function invalidateCache(string $worldId): void
    {
        try {
            $this->cache->forget($this->laravelCacheKey($worldId));
        } catch (Throwable $e) {
            Log::warning('worldpack.cache_forget_failed', ['world_id' => $worldId, 'error' => $e->getMessage()]);
        }

        if (config('cache.default') === 'redis') {
            try {
                Redis::connection('cache')->del($this->sharedRedisKey($worldId));
            } catch (Throwable $e) {
                Log::warning('worldpack.shared_redis_del_failed', ['world_id' => $worldId, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Idempotently append a validated new fantasy race to worlds.races and clear shared cache.
     * Should be called inside a DB transaction only when the player confirms character creation.
     *
     * @param  array<string, mixed>  $race
     */
    public function addRaceIdempotently(string $worldId, array $race): string
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        $world = World::query()->where('id', $cleanWorldId)->lockForUpdate()->first();
        if ($world === null) {
            return (string) ($race['label'] ?? '人類');
        }

        $key = mb_strtolower(trim((string) ($race['key'] ?? '')));
        $label = trim((string) ($race['label'] ?? ''));
        if ($key === '' || $label === '') {
            return $label !== '' ? $label : '人類';
        }

        $existingRaces = is_array($world->races) ? $world->races : [];
        foreach ($existingRaces as $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemKey = mb_strtolower(trim((string) ($item['key'] ?? '')));
            $itemLabel = trim((string) ($item['label'] ?? ''));
            if ($itemKey === $key || mb_strtolower($itemLabel) === mb_strtolower($label)) {
                return $itemLabel !== '' ? $itemLabel : $label;
            }
            $tr = is_array($item['translations'] ?? null) ? $item['translations'] : [];
            foreach ($tr as $localized) {
                if (is_string($localized) && mb_strtolower(trim($localized)) === mb_strtolower($label)) {
                    return $itemLabel !== '' ? $itemLabel : $label;
                }
            }
        }

        $balanced = \App\Modules\PlayerIdentity\Support\RaceAttributeCalculator::enforceCustomRaceBalance($race);

        $existingRaces[] = [
            'key' => $key,
            'label' => $label,
            'playable' => true,
            'entity_kind' => 'sentient',
            'size_tier' => (string) ($balanced['size_tier'] ?? 'medium'),
            'translations' => is_array($race['translations'] ?? null) ? $race['translations'] : ['en' => $key, 'zh-TW' => $label],
            'public_description' => (string) ($race['public_description'] ?? $label),
            'visual_traits' => (string) ($race['visual_traits'] ?? $race['public_description'] ?? $label),
            'visual_prompt_en' => (string) ($race['visual_prompt_en'] ?? 'fantasy humanoid traveler'),
            'mandatory_visual_traits_en' => (string) ($balanced['mandatory_visual_traits_en'] ?? 'fantasy humanoid proportions'),
            'height_range_cm' => $balanced['height_range_cm'],
            'weight_range_kg' => $balanced['weight_range_kg'],
            'attribute_ranges' => $balanced['attribute_ranges'],
            'skin_tone_range' => $balanced['skin_tone_range'],
            'allowed_eye_colors' => $balanced['allowed_eye_colors'],
            'allowed_hair_colors' => $balanced['allowed_hair_colors'],
            'natural_lifespan_years' => (int) ($balanced['natural_lifespan_years'] ?? 100),
            'lifespan_variance_pct' => (int) ($balanced['lifespan_variance_pct'] ?? 20),
        ];

        $world->races = $existingRaces;
        $world->save();
        $this->invalidateCache($cleanWorldId);

        return $label;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeCache(string $worldId, array $payload): void
    {
        try {
            $this->cache->put($this->laravelCacheKey($worldId), $payload, self::CACHE_TTL_SECONDS);
        } catch (Throwable $e) {
            Log::warning('worldpack.cache_write_failed', ['world_id' => $worldId, 'error' => $e->getMessage()]);
        }

        if (config('cache.default') === 'redis') {
            try {
                $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
                if ($encoded !== false) {
                    Redis::connection('cache')->setex($this->sharedRedisKey($worldId), self::CACHE_TTL_SECONDS, $encoded);
                }
            } catch (Throwable $e) {
                Log::warning('worldpack.shared_redis_write_failed', ['world_id' => $worldId, 'error' => $e->getMessage()]);
            }
        }
    }

    private function laravelCacheKey(string $worldId): string
    {
        return "worldpack:{$worldId}";
    }

    private function sharedRedisKey(string $worldId): string
    {
        return "worldpack:{$worldId}";
    }
}
