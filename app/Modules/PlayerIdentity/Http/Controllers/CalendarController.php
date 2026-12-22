<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Http\Controllers;

use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use App\Modules\World\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CalendarController
{
    public function __construct(
        private readonly PlayerCharacterService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $worldId = trim((string) $request->query('world_id', World::DEFAULT_WORLD_ID));
        if ($worldId === '') {
            $worldId = World::DEFAULT_WORLD_ID;
        }
        if (! $this->service->worldExistsAndActive($worldId)) {
            return response()->json([
                'message' => 'Unknown or inactive world_id.',
                'errors' => ['world_id' => ['The selected world_id is invalid.']],
            ], 422);
        }

        return response()->json($this->service->listCalendarsAndRegions($worldId));
    }
}
