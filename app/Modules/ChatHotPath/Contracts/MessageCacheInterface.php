<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Contracts;

interface MessageCacheInterface
{
    /**
     * Retrieve cached hot messages for a room and locale (ordered newest-first).
     *
     * @return ?list<array<string, mixed>>
     */
    public function getLatest(string $roomId, int $limit, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): ?array;

    /**
     * Cache hot messages for a room and locale.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public function putLatest(string $roomId, int $limit, array $messages, int $ttlSeconds = 60, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): void;
}
