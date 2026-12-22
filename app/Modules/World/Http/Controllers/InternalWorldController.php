<?php

declare(strict_types=1);

namespace App\Modules\World\Http\Controllers;

use App\Modules\World\Services\WorldPackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InternalWorldController
{
    public function __construct(
        private readonly WorldPackService $service,
    ) {}

    public function show(string $worldId): JsonResponse
    {
        $pack = $this->service->getInternalWorldPack($worldId);
        if ($pack === null) {
            return response()->json([
                'message' => 'WorldPack not found.',
                'code' => 'WORLD_NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $pack,
        ]);
    }

    public function upsert(Request $request, string $worldId): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'display_name' => ['sometimes', 'string', 'max:160'],
            'slug' => ['sometimes', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'genre' => ['required', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            'default_locale' => ['sometimes', 'string', 'max:16'],
            'localization_tone_prompt' => ['sometimes', 'string'],
            'default_actor_label' => ['sometimes', 'string', 'max:64'],
            'default_actor_label_en' => ['sometimes', 'string', 'max:64'],
            'default_origin_label' => ['sometimes', 'string', 'max:64'],
            'default_origin_label_en' => ['sometimes', 'string', 'max:64'],
            'default_room_id' => ['sometimes', 'string', 'max:64'],
            'genre_rules' => ['required', 'array'],
            'calendar_config' => ['required', 'array'],
            'races' => ['required', 'array'],
            'occupation_baselines' => ['required', 'array'],
            'starting_character_policy' => ['required', 'array'],
            'visual_pipeline' => ['required', 'array'],
        ]);

        $pack = $this->service->upsertWorldPack($worldId, $validated);

        return response()->json([
            'data' => $pack,
        ]);
    }
}
