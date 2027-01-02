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

    public function updateFavorite(Request $request, string $entityType, string $entityId): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json([
                'message' => 'Authentication required to manage favorites.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'is_favorited' => ['required', 'boolean'],
            'updated_at_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $result = $this->service->upsertFavorite(
            $user,
            $worldId,
            $entityType,
            $entityId,
            (bool) $validated['is_favorited'],
            (int) ($validated['updated_at_ms'] ?? 0),
        );

        if ($result === null) {
            return response()->json([
                'message' => 'Storybook not found.',
                'code' => 'STORYBOOK_NOT_FOUND',
            ], 404);
        }

        return response()->json(['data' => $result]);
    }

    public function updateProgress(Request $request, string $entityType, string $entityId): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json([
                'message' => 'Authentication required to save reading progress.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'message_id' => ['required', 'string', 'min:1', 'max:32'],
            'star_timestamp' => ['nullable', 'integer', 'min:0'],
            'chapter_id' => ['nullable', 'string', 'max:32'],
            'updated_at_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $result = $this->service->upsertProgress(
            $user,
            $worldId,
            $entityType,
            $entityId,
            (string) $validated['message_id'],
            isset($validated['star_timestamp']) ? (int) $validated['star_timestamp'] : null,
            $validated['chapter_id'] ?? null,
            (int) ($validated['updated_at_ms'] ?? 0),
        );

        if ($result === null) {
            return response()->json([
                'message' => 'Storybook not found.',
                'code' => 'STORYBOOK_NOT_FOUND',
            ], 404);
        }

        return response()->json(['data' => $result]);
    }

    public function storeBookmark(Request $request, string $entityType, string $entityId): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json([
                'message' => 'Authentication required to add bookmarks.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'message_id' => ['required', 'string', 'min:1', 'max:32'],
            'chapter_id' => ['nullable', 'string', 'max:32'],
            'star_timestamp' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:160'],
            'excerpt' => ['nullable', 'string', 'max:240'],
            'updated_at_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $result = $this->service->upsertBookmark(
            $user,
            $worldId,
            $entityType,
            $entityId,
            (string) $validated['message_id'],
            $validated['chapter_id'] ?? null,
            (int) ($validated['star_timestamp'] ?? 0),
            $validated['note'] ?? null,
            $validated['excerpt'] ?? null,
            (int) ($validated['updated_at_ms'] ?? 0),
        );

        if ($result === null) {
            return response()->json([
                'message' => 'Storybook not found.',
                'code' => 'STORYBOOK_NOT_FOUND',
            ], 404);
        }

        return response()->json(['data' => $result]);
    }

    public function destroyBookmark(Request $request, string $bookmarkId): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json([
                'message' => 'Authentication required to delete a bookmark.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'updated_at_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        $result = $this->service->deleteBookmark(
            $user,
            $bookmarkId,
            (int) ($validated['updated_at_ms'] ?? 0),
        );

        if ($result['status'] !== 200) {
            return response()->json([
                'message' => $result['message'] ?? 'Unable to delete bookmark.',
                'code' => $result['code'] ?? 'ERROR',
            ], $result['status']);
        }

        return response()->json(['deleted' => true]);
    }

    public function syncShelf(Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if ($user === null) {
            return response()->json([
                'message' => 'Authentication required to sync reading shelf.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'world_id' => ['nullable', 'string', 'max:64'],
            'states' => ['nullable', 'array', 'max:500'],
            'states.*.entity_type' => ['required', 'in:character,npc'],
            'states.*.entity_id' => ['required', 'string', 'max:64'],
            'states.*.is_favorited' => ['nullable', 'boolean'],
            'states.*.favorited_updated_at' => ['nullable', 'integer', 'min:0'],
            'states.*.last_read_message_id' => ['nullable', 'string', 'max:32'],
            'states.*.last_read_star_timestamp' => ['nullable', 'integer', 'min:0'],
            'states.*.last_read_chapter_id' => ['nullable', 'string', 'max:32'],
            'states.*.progress_updated_at' => ['nullable', 'integer', 'min:0'],
            'bookmarks' => ['nullable', 'array', 'max:1000'],
            'bookmarks.*.entity_type' => ['required', 'in:character,npc'],
            'bookmarks.*.entity_id' => ['required', 'string', 'max:64'],
            'bookmarks.*.message_id' => ['required', 'string', 'max:32'],
            'bookmarks.*.chapter_id' => ['nullable', 'string', 'max:32'],
            'bookmarks.*.star_timestamp' => ['nullable', 'integer', 'min:0'],
            'bookmarks.*.note' => ['nullable', 'string', 'max:160'],
            'bookmarks.*.excerpt' => ['nullable', 'string', 'max:240'],
            'bookmarks.*.is_deleted' => ['nullable', 'boolean'],
            'bookmarks.*.updated_at' => ['nullable', 'integer', 'min:0'],
        ]);

        $worldId = trim((string) ($validated['world_id'] ?? World::DEFAULT_WORLD_ID));
        $merged = $this->service->syncShelf(
            $user,
            $worldId,
            $validated['states'] ?? [],
            $validated['bookmarks'] ?? [],
        );

        return response()->json(['data' => $merged]);
    }
}
