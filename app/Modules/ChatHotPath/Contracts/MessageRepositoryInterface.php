<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Contracts;

interface MessageRepositoryInterface
{
    /**
     * Fetch up to ($limit + 1) messages in descending ID order for cursor pagination.
     * Never uses SQL OFFSET.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchCursorPage(string $roomId, ?string $beforeId, int $limit, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): array;
}
