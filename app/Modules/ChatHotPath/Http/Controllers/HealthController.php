<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Http\Controllers;

use App\Modules\ChatHotPath\Services\ChatHotPathService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

final class HealthController
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'service' => 'chat-hotpath',
            'engine' => ChatHotPathService::ENGINE_NAME,
            'version' => (string) config('app.version', 'dev'),
            'timestamp' => Carbon::now('UTC')->toIso8601String(),
        ]);
    }
}
