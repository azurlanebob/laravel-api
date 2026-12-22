<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Http\Controllers;

use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use App\Modules\World\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CharacterController
{
    public function __construct(
        private readonly PlayerCharacterService $service,
        private readonly UserContextResolver $userResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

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

        return response()->json(
            $this->service->listCharacters($user->sub, $worldId),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $worldId = trim((string) ($request->input('world_id', $request->query('world_id', World::DEFAULT_WORLD_ID))));
        if ($worldId === '') {
            $worldId = World::DEFAULT_WORLD_ID;
        }
        if (! $this->service->worldExistsAndActive($worldId)) {
            return response()->json([
                'message' => 'Unknown or inactive world_id.',
                'errors' => ['world_id' => ['The selected world_id is invalid.']],
            ], 422);
        }

        $policy = $this->service->resolveCreationPolicy($worldId);

        $validated = $request->validate([
            'world_id' => ['sometimes', 'string', 'max:64'],
            'activate' => ['sometimes', 'boolean'],
            'age' => ['required', 'integer', 'min:1'],
            'time_period' => ['sometimes', 'string', Rule::in(StarCalendar::CREATION_PERIOD_VALUES)],
            'starting_star_time' => ['required', 'array'],
            'starting_star_time.year' => ['required', 'integer', 'min:1', 'max:999999'],
            'starting_star_time.month' => ['required', 'integer', 'min:1', 'max:12'],
            'starting_star_time.day' => ['required', 'integer', 'min:1', 'max:30'],
            'starting_star_time.hour' => ['sometimes', 'integer', 'min:0', 'max:23'],
            'starting_star_time.minute' => ['sometimes', 'integer', 'min:0', 'max:59'],
            'starting_star_time.time_period' => ['sometimes', 'string', Rule::in(StarCalendar::CREATION_PERIOD_VALUES)],
            'appearance_template' => [
                'sometimes',
                'string',
                Rule::in(array_keys($policy['appearance_templates'])),
            ],
            'visibility_profile' => ['sometimes', 'array'],
            'visibility_profile.race' => ['sometimes', 'string', Rule::in($policy['races'])],
            'visibility_profile.gender' => ['sometimes', 'string', Rule::in($policy['genders'])],
            'visibility_profile.body_type' => ['sometimes', 'string', Rule::in($policy['body_types'])],
            'visibility_profile.appearance_template' => [
                'sometimes',
                'string',
                Rule::in(array_keys($policy['appearance_templates'])),
            ],
            'visibility_profile.visible_equipment' => ['sometimes', 'array', 'max:5'],
            'visibility_profile.visible_equipment.*' => [
                'string',
                Rule::in($policy['visible_equipment']),
            ],
        ]);

        return response()->json(
            ['data' => $this->service->createCharacter($user->sub, $validated, $worldId)],
            201,
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        // Canonical Rule §2.1: Character identity cards are locked read-only once created.
        // Only story-driven extraction in go-chat may append new facts.
        return response()->json([
            'message' => '身份卡已鎖定為唯讀，所有名稱、能力與經歷只能透過故事對話自然更新，無法手動修改。',
            'code' => 'IDENTITY_CARD_LOCKED',
            'character_id' => $id,
        ], 403);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        return response()->json([
            'data' => $this->service->activateCharacter($user->sub, $id),
        ]);
    }
}
