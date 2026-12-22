<?php

declare(strict_types=1);

namespace App\Modules\World\Http\Controllers;

use App\Modules\World\Services\WorldPackService;
use Illuminate\Http\JsonResponse;

final class WorldController
{
    public function __construct(
        private readonly WorldPackService $service,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->service->listPublicWorlds(),
        ]);
    }

    public function show(string $worldId): JsonResponse
    {
        $world = $this->service->getPublicWorld($worldId);
        if ($world === null) {
            return response()->json([
                'message' => 'World not found.',
                'code' => 'WORLD_NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $world,
        ]);
    }
}
