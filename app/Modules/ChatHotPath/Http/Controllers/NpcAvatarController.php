<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Http\Controllers;

use App\Modules\ChatHotPath\Models\NpcAvatar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NpcAvatarController
{
    public function index(Request $request, string $npcId): JsonResponse
    {
        $validated = $request->validate([
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
        ]);

        $asOfStarTimestamp = isset($validated['as_of_star_timestamp'])
            ? (int) $validated['as_of_star_timestamp']
            : 0;

        $rows = NpcAvatar::query()
            ->where('npc_id', $npcId)
            ->where('effective_star_timestamp', '<=', $asOfStarTimestamp)
            ->orderBy('effective_star_timestamp')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $avatars = $rows->map(static fn (NpcAvatar $row): array => $row->toApiArray())->values()->all();
        $activeAvatar = $avatars !== [] ? $avatars[count($avatars) - 1]['image_url'] : null;

        return response()->json([
            'data' => $avatars,
            'meta' => [
                'npc_id' => $npcId,
                'as_of_star_timestamp' => $asOfStarTimestamp,
                'active_avatar_url' => $activeAvatar,
            ],
        ]);
    }
}
