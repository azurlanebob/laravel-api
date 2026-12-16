<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Http\Controllers;

use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NpcKnowledgeController
{
    public function __construct(
        private readonly PlayerCharacterService $service,
        private readonly UserContextResolver $userResolver,
    ) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $validated = $request->validate([
            'npc_id' => ['nullable', 'string', 'max:64'],
        ]);
        $npcId = isset($validated['npc_id']) ? (string) $validated['npc_id'] : null;

        return response()->json([
            'data' => $this->service->listNpcKnowledge($user->sub, $id, $npcId),
        ]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $validated = $request->validate([
            'npc_id' => ['required', 'string', 'max:64'],
            'fact_category' => ['required', 'string', 'in:identity,skill,passive,equipment,story,suspicion'],
            'fact_content' => ['required', 'string', 'max:255'],
            'source_type' => ['required', 'string', 'in:self_disclosed,heard_from_player,heard_from_npc,observed'],
            'source_actor_id' => ['nullable', 'string', 'max:128'],
            'source_actor_name' => ['required', 'string', 'max:120'],
            'room_id' => ['nullable', 'string', 'max:64'],
            'learned_at' => ['nullable', 'date'],
        ]);

        return response()->json([
            'data' => $this->service->recordNpcKnowledge($user->sub, $id, $validated),
        ], 201);
    }

    public function destroy(Request $request, string $id, string $knowledgeId): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $this->service->deleteNpcKnowledge($user->sub, $id, $knowledgeId);

        return response()->json([
            'deleted' => true,
            'id' => $knowledgeId,
        ]);
    }
}
