<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Services;

use App\Modules\ChatHotPath\Contracts\MessageCacheInterface;
use App\Modules\ChatHotPath\Contracts\MessageRepositoryInterface;
use App\Modules\ChatHotPath\Support\SupportedLocales;
use App\Support\Tracing\OtlpTracer;

final class ChatHotPathService
{
    public const ENGINE_NAME = 'laravel-swoole';

    public function __construct(
        private readonly MessageRepositoryInterface $repository,
        private readonly MessageCacheInterface $cache,
        private readonly OtlpTracer $tracer,
    ) {}

    /**
     * Fetch room messages following the OpenAPI 3.1 contract:
     * - Hot path (no before_id): reads Redis Sentinel cache first, populates on miss.
     * - Historical path (with before_id): cursor pagination directly against TiDB.
     *
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{next_cursor: ?string, has_more: bool, cache_hit: bool, engine: string}
     * }
     */
    public function listMessages(string $roomId, ?string $beforeId, int $limit, string $locale = 'en', ?int $viewerStarTimestamp = null): array
    {
        $viewerLocale = SupportedLocales::normalize($locale);
        $isHotLatestQuery = $beforeId === null || $beforeId === '';
        $cacheHit = false;
        $rows = null;

        if ($isHotLatestQuery) {
            $rows = $this->tracer->traceChild(
                'redis.hot_cache.get',
                ['db.system' => 'redis', 'chat.room_id' => $roomId, 'chat.locale' => $viewerLocale],
                fn (): ?array => $this->cache->getLatest($roomId, $limit, $viewerLocale, $viewerStarTimestamp),
            );
            if ($rows !== null) {
                $cacheHit = true;
            }
        }

        if ($rows === null) {
            $rows = $this->tracer->traceChild(
                'tidb.cursor_query',
                [
                    'db.system' => 'mysql',
                    'db.name' => (string) config('database.connections.mysql.database', 'azurlane'),
                    'db.operation' => 'SELECT',
                    'db.sql.table' => 'chat_messages',
                    'chat.room_id' => $roomId,
                    'chat.locale' => $viewerLocale,
                ],
                fn (): array => $this->repository->fetchCursorPage($roomId, $beforeId, $limit, $viewerLocale, $viewerStarTimestamp),
            );

            $hasPending = false;
            foreach ($rows as $row) {
                if (! empty($row['translation_pending'])) {
                    $hasPending = true;
                    break;
                }
            }

            if ($isHotLatestQuery && ! $hasPending) {
                $this->tracer->traceChild(
                    'redis.hot_cache.put',
                    ['db.system' => 'redis', 'chat.room_id' => $roomId, 'chat.locale' => $viewerLocale],
                    function () use ($roomId, $limit, $rows, $viewerLocale, $viewerStarTimestamp): void {
                        $this->cache->putLatest($roomId, $limit, $rows, 60, $viewerLocale, $viewerStarTimestamp);
                    },
                );
            }
        }

        $hasMore = count($rows) > $limit;
        $items = $hasMore ? array_slice($rows, 0, $limit) : $rows;
        $lastItem = $items !== [] ? $items[count($items) - 1] : null;
        $nextCursor = ($hasMore && $lastItem !== null) ? (string) $lastItem['id'] : null;

        return [
            'data' => array_values($items),
            'meta' => [
                'next_cursor' => $nextCursor,
                'has_more' => $hasMore,
                'cache_hit' => $cacheHit,
                'engine' => self::ENGINE_NAME,
            ],
        ];
    }
}
