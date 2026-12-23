<?php

declare(strict_types=1);

namespace App\Modules\Economy\Http\Controllers;

use App\Modules\Economy\Services\EconomyService;
use App\Modules\Economy\Services\ItemTimelineService;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use App\Modules\World\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EconomyController
{
    public function __construct(
        private readonly EconomyService $economy,
        private readonly UserContextResolver $userResolver,
        private readonly ItemTimelineService $itemTimeline,
    ) {}

    public function worldCurrencies(Request $request, string $worldId): JsonResponse
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;

        return response()->json([
            'world_id' => $cleanWorldId,
            'data' => $this->economy->listWorldCurrencies($cleanWorldId),
        ]);
    }

    public function characterAssets(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        return response()->json([
            'data' => $this->economy->getCharacterAssets($user->sub, $id),
        ]);
    }

    public function lockedAssetsMutation(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        return response()->json([
            'message' => '行囊與錢袋已鎖定為唯讀，所有買賣、贈與與物品異動僅能透過純文字故事進行。',
            'code' => 'IDENTITY_CARD_LOCKED',
            'character_id' => $id,
        ], 403);
    }

    public function itemTimeline(Request $request, string $inventoryId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'locale' => ['nullable', 'string', 'max:16'],
            'as_of_star_timestamp' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = isset($validated['world_id']) ? trim((string) $validated['world_id']) : null;
        $locale = (string) ($validated['locale'] ?? 'en');
        $asOfTs = array_key_exists('as_of_star_timestamp', $validated) && $validated['as_of_star_timestamp'] !== null
            ? (int) $validated['as_of_star_timestamp']
            : null;

        $payload = $this->itemTimeline->getItemTimeline($inventoryId, $worldId, $locale, $asOfTs);
        if ($payload === null) {
            return response()->json([
                'message' => 'Item chronicle not found.',
                'code' => 'ITEM_NOT_FOUND',
            ], 404);
        }

        return response()->json($payload);
    }
}
