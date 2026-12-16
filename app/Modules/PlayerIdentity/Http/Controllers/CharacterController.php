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
            $this->service->listCharacters($user->sub, $user->name),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $validated = $request->validate($this->characterRules(requireName: true));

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

        $validated = $request->validate($this->characterRules(requireName: false));

        return response()->json([
            'data' => $this->service->updateCharacter($user->sub, $id, $validated),
        ]);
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

    /**
     * @return array<string, mixed>
     */
    private function characterRules(bool $requireName): array
    {
        return [
            'name' => [$requireName ? 'required' : 'sometimes', 'string', 'max:64'],
            'activate' => ['sometimes', 'boolean'],
            'visibility_profile' => ['sometimes', 'array'],
            'visibility_profile.race' => ['sometimes', 'nullable', 'string', 'max:64'],
            'visibility_profile.body_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'visibility_profile.appearance_notes' => ['sometimes', 'nullable', 'string', 'max:300'],
            'visibility_profile.visible_equipment' => ['sometimes', 'array', 'max:20'],
            'visibility_profile.visible_equipment.*' => ['string', 'max:64'],
            'identity_card' => ['sometimes', 'array'],
            'identity_card.origins' => ['sometimes', 'array', 'max:20'],
            'identity_card.origins.*' => ['string', 'max:64'],
            'identity_card.titles' => ['sometimes', 'array', 'max:20'],
            'identity_card.titles.*' => ['string', 'max:64'],
            'identity_card.skills' => ['sometimes', 'array', 'max:30'],
            'identity_card.skills.*' => ['string', 'max:64'],
            'identity_card.passives' => ['sometimes', 'array', 'max:30'],
            'identity_card.passives.*' => ['string', 'max:64'],
            'identity_card.items' => ['sometimes', 'array', 'max:30'],
            'identity_card.items.*' => ['string', 'max:64'],
            'identity_card.backstory' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
