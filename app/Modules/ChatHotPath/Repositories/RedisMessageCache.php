<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Repositories;

use App\Modules\ChatHotPath\Contracts\MessageCacheInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RedisMessageCache implements MessageCacheInterface
{
    public function __construct(
        private readonly CacheRepository $cache,
    ) {}

    public function getLatest(string $roomId, int $limit, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): ?array
    {
        try {
            $cached = $this->cache->get($this->cacheKey($roomId, $limit, $locale, $viewerStarTimestamp, $characterId));

            return is_array($cached) ? $cached : null;
        } catch (Throwable $e) {
            // Fail-open to TiDB if Redis is temporarily unavailable
            Log::warning('chat_hotpath.cache_read_failed', [
                'room_id' => $roomId,
                'character_id' => $characterId,
                'locale' => $locale,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function putLatest(string $roomId, int $limit, array $messages, int $ttlSeconds = 60, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): void
    {
        try {
            $this->cache->put($this->cacheKey($roomId, $limit, $locale, $viewerStarTimestamp, $characterId), $messages, $ttlSeconds);
        } catch (Throwable $e) {
            Log::warning('chat_hotpath.cache_write_failed', [
                'room_id' => $roomId,
                'character_id' => $characterId,
                'locale' => $locale,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function cacheKey(string $roomId, int $limit, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): string
    {
        $base = "chat:room:{$roomId}:latest:{$limit}:{$locale}";
        if ($characterId !== null && $characterId !== '') {
            $base .= ":c{$characterId}";
        }
        if ($viewerStarTimestamp !== null && $viewerStarTimestamp > 0) {
            $base .= ":t{$viewerStarTimestamp}";
        }

        return $base;
    }
}
