<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Repositories;

use App\Modules\ChatHotPath\Contracts\MessageRepositoryInterface;
use App\Modules\ChatHotPath\Models\ChatMessage;

final class TiDbMessageRepository implements MessageRepositoryInterface
{
    public function fetchCursorPage(string $roomId, ?string $beforeId, int $limit): array
    {
        $query = ChatMessage::query()
            ->where('room_id', $roomId)
            ->orderByDesc('id');

        if ($beforeId !== null && $beforeId !== '') {
            $query->where('id', '<', $beforeId);
        }

        // Fetch limit + 1 rows to determine `has_more` without running COUNT(*) or OFFSET
        return $query
            ->limit($limit + 1)
            ->get()
            ->map(static fn (ChatMessage $message): array => $message->toContractArray())
            ->values()
            ->all();
    }
}
