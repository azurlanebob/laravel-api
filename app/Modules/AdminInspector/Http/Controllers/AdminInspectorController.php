<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Http\Controllers;

use App\Modules\AdminInspector\Services\AdminInspectorService;
use App\Modules\World\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminInspectorController
{
    public function __construct(
        private readonly AdminInspectorService $service,
    ) {}

    public function npcs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:120'],
            'entity_kind' => ['nullable', 'string', 'in:all,sentient,creature'],
            'status' => ['nullable', 'string', 'in:all,present,errand,departed,dead'],
            'as_of_character_id' => ['nullable', 'string', 'max:64'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'sort_by' => ['nullable', 'string', 'in:star_time,created_at'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID)) ?: World::DEFAULT_WORLD_ID;

        return response()->json(
            $this->service->listNpcs([
                'world_id' => $worldId,
                'q' => (string) ($validated['q'] ?? ''),
                'entity_kind' => (string) ($validated['entity_kind'] ?? 'all'),
                'status' => (string) ($validated['status'] ?? 'all'),
                'as_of_character_id' => isset($validated['as_of_character_id']) ? trim((string) $validated['as_of_character_id']) : null,
                'as_of_star_timestamp' => isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : null,
                'sort_by' => (string) ($validated['sort_by'] ?? 'star_time'),
            ]),
        );
    }

    public function showNpc(Request $request, string $npcId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'as_of_character_id' => ['nullable', 'string', 'max:64'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'sort_by' => ['nullable', 'string', 'in:star_time,created_at'],
            'dialogue_character_id' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $this->service->inspectNpc($npcId, [
            'world_id' => isset($validated['world_id']) ? trim((string) $validated['world_id']) : null,
            'as_of_character_id' => isset($validated['as_of_character_id']) ? trim((string) $validated['as_of_character_id']) : null,
            'as_of_star_timestamp' => isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : null,
            'sort_by' => (string) ($validated['sort_by'] ?? 'star_time'),
            'dialogue_character_id' => isset($validated['dialogue_character_id']) ? trim((string) $validated['dialogue_character_id']) : null,
        ]);

        if ($result === null) {
            return response()->json([
                'message' => 'NPC not found.',
                'code' => 'NPC_NOT_FOUND',
            ], 404);
        }

        return response()->json($result);
    }

    public function characters(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:120'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'sort_by' => ['nullable', 'string', 'in:star_time,created_at'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID)) ?: World::DEFAULT_WORLD_ID;

        return response()->json(
            $this->service->listCharacters([
                'world_id' => $worldId,
                'q' => (string) ($validated['q'] ?? ''),
                'as_of_star_timestamp' => isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : null,
                'sort_by' => (string) ($validated['sort_by'] ?? 'star_time'),
            ]),
        );
    }

    public function showCharacter(Request $request, string $characterId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'sort_by' => ['nullable', 'string', 'in:star_time,created_at'],
        ]);

        $result = $this->service->inspectCharacter($characterId, [
            'world_id' => isset($validated['world_id']) ? trim((string) $validated['world_id']) : null,
            'as_of_star_timestamp' => isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : null,
            'sort_by' => (string) ($validated['sort_by'] ?? 'star_time'),
        ]);

        if ($result === null) {
            return response()->json([
                'message' => 'Character not found.',
                'code' => 'CHARACTER_NOT_FOUND',
            ], 404);
        }

        return response()->json($result);
    }

    public function showItem(Request $request, string $inventoryId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'sort_by' => ['nullable', 'string', 'in:star_time,created_at'],
        ]);

        $result = $this->service->inspectItem($inventoryId, [
            'world_id' => isset($validated['world_id']) ? trim((string) $validated['world_id']) : null,
            'as_of_star_timestamp' => isset($validated['as_of_star_timestamp']) ? (int) $validated['as_of_star_timestamp'] : null,
            'sort_by' => (string) ($validated['sort_by'] ?? 'star_time'),
        ]);

        if ($result === null) {
            return response()->json([
                'message' => 'Inventory item not found.',
                'code' => 'ITEM_NOT_FOUND',
            ], 404);
        }

        return response()->json($result);
    }
}
