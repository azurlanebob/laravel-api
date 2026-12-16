<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Contracts;

interface MessageCacheInterface
{
    /**
     * Retrieve cached hot messages for a room (ordered newest-first).
     *
     * @return ?list<array{id: string, room_id: string, sender_id: string, content: string, attachment_url: ?string, created_at: string}>
     */
    public function getLatest(string $roomId, int $limit): ?array;

    /**
     * Cache hot messages for a room.
     *
     * @param list<array{id: string, room_id: string, sender_id: string, content: string, attachment_url: ?string, created_at: string}> $messages
     */
    public function putLatest(string $roomId, int $limit, array $messages, int $ttlSeconds = 60): void;
}
