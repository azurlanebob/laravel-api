<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Http\Controllers;

use App\Modules\ChatHotPath\Models\ActorAvatar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ActorAvatarController
{
    public function index(Request $request, string $actorType, string $actorId): JsonResponse
    {
        if (! in_array($actorType, [ActorAvatar::ACTOR_TYPE_NPC, ActorAvatar::ACTOR_TYPE_CHARACTER], true)) {
            return response()->json([
                'message' => 'Invalid actor_type.',
                'errors' => ['actor_type' => ['Must be npc or character.']],
            ], 422);
        }

        $validated = $request->validate([
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
        ]);

        $asOfStarTimestamp = isset($validated['as_of_star_timestamp'])
            ? (int) $validated['as_of_star_timestamp']
            : 0;

        $rows = ActorAvatar::query()
            ->where('actor_type', $actorType)
            ->where('actor_id', $actorId)
            ->where('effective_star_timestamp', '<=', $asOfStarTimestamp)
            ->orderBy('effective_star_timestamp')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $avatars = $rows->map(static fn (ActorAvatar $row): array => $row->toApiArray())->values()->all();
        $activeAvatar = $avatars !== [] ? $avatars[count($avatars) - 1]['image_url'] : null;

        $meta = [
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'as_of_star_timestamp' => $asOfStarTimestamp,
            'active_avatar_url' => $activeAvatar,
        ];
        if ($actorType === ActorAvatar::ACTOR_TYPE_NPC) {
            $meta['npc_id'] = $actorId;
        }

        return response()->json([
            'data' => $avatars,
            'meta' => $meta,
        ]);
    }

    public function npcIndex(Request $request, string $npcId): JsonResponse
    {
        return $this->index($request, ActorAvatar::ACTOR_TYPE_NPC, $npcId);
    }
}
