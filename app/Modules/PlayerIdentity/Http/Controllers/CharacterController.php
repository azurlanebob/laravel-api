<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Http\Controllers;

use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        return response()->json(
            $this->service->listCharacters($user->sub),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $validated = $request->validate([
            'activate' => ['sometimes', 'boolean'],
            'appearance_template' => ['sometimes', 'string', 'in:ordinary,traveler,rugged,elegant'],
        ]);

        return response()->json(
            ['data' => $this->service->createCharacter($user->sub, $validated)],
            201,
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        return response()->json([
            'message' => '身份卡已鎖定唯讀，所有名稱、能力與經歷只能透過聊天故事自然更新。',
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
