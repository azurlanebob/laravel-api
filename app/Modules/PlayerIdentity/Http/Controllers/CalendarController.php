<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Http\Controllers;

use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use Illuminate\Http\JsonResponse;

final class CalendarController
{
    public function __construct(
        private readonly PlayerCharacterService $service,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json($this->service->listCalendarsAndRegions());
    }
}
