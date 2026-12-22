<?php

declare(strict_types=1);

namespace App\Modules\Storybook\Http\Controllers;

use App\Modules\ChatHotPath\Support\SupportedLocales;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use App\Modules\Storybook\Services\StorybookService;
use App\Modules\World\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StorybookController
{
    public function __construct(
        private readonly StorybookService $service,
        private readonly UserContextResolver $userResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'entity_type' => ['nullable', 'in:all,character,npc'],
            'locale' => ['nullable', 'string', 'max:16'],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $locale = SupportedLocales::normalize(
            $validated['locale'] ?? SupportedLocales::fromAcceptLanguage($request->header('Accept-Language')),
        );
        $viewer = $this->userResolver->resolve($request);

        $items = $this->service->listStorybooks(
            $worldId,
            $validated['entity_type'] ?? 'all',
            $locale,
            $validated['search'] ?? null,
            $viewer,
        );

        return response()->json([
            'data' => $items,
            'meta' => [
                'world_id' => $worldId,
                'locale' => $locale,
                'total' => count($items),
            ],
        ]);
    }

    public function show(Request $request, string $entityType, string $entityId): JsonResponse
    {
        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'locale' => ['nullable', 'string', 'max:16'],
            'chapter_id' => ['nullable', 'string', 'max:32'],
            'after_star_ts' => ['nullable', 'integer', 'min:0'],
            'after_id' => ['nullable', 'string', 'max:32'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $locale = SupportedLocales::normalize(
            $validated['locale'] ?? SupportedLocales::fromAcceptLanguage($request->header('Accept-Language')),
        );
        $viewer = $this->userResolver->resolve($request);

        $result = $this->service->getStorybook(
            $entityType,
            $entityId,
            $worldId,
            $locale,
            $validated['chapter_id'] ?? null,
            isset($validated['after_star_ts']) ? (int) $validated['after_star_ts'] : null,
            $validated['after_id'] ?? null,
            isset($validated['limit']) ? (int) $validated['limit'] : 40,
            $viewer,
        );

        if ($result === null) {
            return response()->json([
                'message' => 'Storybook not found.',
                'code' => 'STORYBOOK_NOT_FOUND',
            ], 404);
        }

        return response()->json($result);
    }

    public function renameChapter(Request $request, string $chapterId): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json([
                'message' => 'Authentication required to rename a chapter.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'min:1', 'max:120'],
            'reset_to_default' => ['nullable', 'boolean'],
            'locale' => ['nullable', 'string', 'max:16'],
        ]);

        $reset = (bool) ($validated['reset_to_default'] ?? false);
        $title = isset($validated['title']) ? trim((string) $validated['title']) : null;
        if (! $reset && ($title === null || $title === '')) {
            return response()->json([
                'message' => 'Chapter title is required unless resetting to default.',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $locale = SupportedLocales::normalize(
            $validated['locale'] ?? SupportedLocales::fromAcceptLanguage($request->header('Accept-Language')),
        );

        $result = $this->service->renameChapter($chapterId, $user, $title, $reset, $locale);
        if ($result['status'] !== 200) {
            return response()->json([
                'message' => $result['message'] ?? 'Unable to update chapter.',
                'code' => $result['code'] ?? 'ERROR',
            ], $result['status']);
        }

        return response()->json(['data' => $result['data']]);
    }
}
