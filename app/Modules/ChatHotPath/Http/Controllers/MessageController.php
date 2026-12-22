<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Http\Controllers;

use App\Modules\ChatHotPath\Services\ChatHotPathService;
use App\Modules\ChatHotPath\Support\SupportedLocales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MessageController
{
    public function __construct(
        private readonly ChatHotPathService $service,
    ) {}

    public function index(Request $request, string $roomId): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'string', 'max:32'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'locale' => ['nullable', 'string', 'max:32'],
            'viewer_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'character_id' => ['nullable', 'string', 'max:64'],
        ]);

        $beforeId = isset($validated['before_id']) ? (string) $validated['before_id'] : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 50;
        $viewerStarTimestamp = isset($validated['viewer_star_timestamp'])
            ? (int) $validated['viewer_star_timestamp']
            : null;
        $characterId = isset($validated['character_id']) && trim((string) $validated['character_id']) !== ''
            ? trim((string) $validated['character_id'])
            : null;
        $rawLocale = isset($validated['locale']) && trim((string) $validated['locale']) !== ''
            ? (string) $validated['locale']
            : null;
        $locale = $rawLocale !== null
            ? SupportedLocales::normalize($rawLocale)
            : SupportedLocales::fromAcceptLanguage($request->header('Accept-Language'));

        return response()->json(
            $this->service->listMessages($roomId, $beforeId, $limit, $locale, $viewerStarTimestamp, $characterId),
        );
    }
}
