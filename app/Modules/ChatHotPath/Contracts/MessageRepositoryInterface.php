<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Contracts;

interface MessageRepositoryInterface
{
    /**
     * Fetch up to ($limit + 1) messages in descending ID order for cursor pagination.
     * Never uses SQL OFFSET.
     *
     * @return list<array{id: string, room_id: string, sender_id: string, content: string, attachment_url: ?string, created_at: string}>
     */
    public function fetchCursorPage(string $roomId, ?string $beforeId, int $limit): array;
}
