<?php

declare(strict_types=1);

use App\Modules\AdminInspector\Http\Controllers\AdminInspectorController;
use App\Modules\AdminInspector\Http\Controllers\AuthMeController;
use App\Modules\AdminInspector\Http\Middleware\AdminOnlyMiddleware;
use App\Modules\ChatHotPath\Http\Controllers\ActorAvatarController;
use App\Modules\ChatHotPath\Http\Controllers\HealthController;
use App\Modules\ChatHotPath\Http\Controllers\MessageController;
use App\Modules\Economy\Http\Controllers\EconomyController;
use App\Modules\MediaStorage\Http\Controllers\UploadController;
use App\Modules\PlayerIdentity\Http\Controllers\CalendarController;
use App\Modules\PlayerIdentity\Http\Controllers\CharacterController;
use App\Modules\PlayerIdentity\Http\Controllers\NpcKnowledgeController;
use App\Modules\Storybook\Http\Controllers\StorybookController;
use App\Modules\World\Http\Controllers\InternalWorldController;
use App\Modules\World\Http\Controllers\LocationController;
use App\Modules\World\Http\Controllers\WorldController;
use App\Modules\World\Http\Middleware\InternalTokenMiddleware;
use Illuminate\Support\Facades\Route;

Route::get('/healthz', HealthController::class);

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/google', [AuthMeController::class, 'loginWithGoogle']);
    Route::post('/auth/logout', [AuthMeController::class, 'logout']);
    Route::get('/auth/me', [AuthMeController::class, 'show']);

    Route::prefix('admin')->middleware(AdminOnlyMiddleware::class)->group(function (): void {
        Route::get('/inspector/npcs', [AdminInspectorController::class, 'npcs']);
        Route::get('/inspector/npcs/{npcId}', [AdminInspectorController::class, 'showNpc'])
            ->where('npcId', '[A-Za-z0-9_-]{1,64}');
        Route::get('/inspector/characters', [AdminInspectorController::class, 'characters']);
        Route::get('/inspector/characters/{characterId}', [AdminInspectorController::class, 'showCharacter'])
            ->where('characterId', '[A-Za-z0-9_-]{1,64}');
        Route::get('/inspector/items/{inventoryId}', [AdminInspectorController::class, 'showItem'])
            ->where('inventoryId', '[A-Za-z0-9_-]{1,64}');
    });

    Route::get('/worlds', [WorldController::class, 'index']);
    Route::get('/worlds/{worldId}', [WorldController::class, 'show'])
        ->where('worldId', '[A-Za-z0-9_-]+');
    Route::get('/worlds/{worldId}/currencies', [EconomyController::class, 'worldCurrencies'])
        ->where('worldId', '[A-Za-z0-9_-]+');
    Route::get('/worlds/{worldId}/locations', [LocationController::class, 'index'])
        ->where('worldId', '[A-Za-z0-9_-]+');
    Route::get('/worlds/{worldId}/map', [LocationController::class, 'worldMap'])
        ->where('worldId', '[A-Za-z0-9_-]+');
    Route::get('/locations/{locationId}/state', [LocationController::class, 'state'])
        ->where('locationId', '[A-Za-z0-9_-]+');
    Route::get('/locations/{locationId}/visuals', [LocationController::class, 'visuals'])
        ->where('locationId', '[A-Za-z0-9_-]+');
    Route::get('/locations/{locationId}/timeline', [LocationController::class, 'timeline'])
        ->where('locationId', '[A-Za-z0-9_-]+');

    Route::prefix('internal')->middleware(InternalTokenMiddleware::class)->group(function (): void {
        Route::get('/worlds/{worldId}', [InternalWorldController::class, 'show'])
            ->where('worldId', '[A-Za-z0-9_-]+');
        Route::put('/worlds/{worldId}', [InternalWorldController::class, 'upsert'])
            ->where('worldId', '[A-Za-z0-9_-]+');
    });

    Route::get('/calendars', [CalendarController::class, 'index']);

    Route::get('/rooms/{roomId}/messages', [MessageController::class, 'index'])
        ->where('roomId', '[A-Za-z0-9_-]+');

    Route::get('/actors/{actorType}/{actorId}/avatars', [ActorAvatarController::class, 'index'])
        ->whereIn('actorType', ['npc', 'character'])
        ->where('actorId', '[A-Za-z0-9_-]{1,64}');

    Route::get('/npcs/{npcId}/avatars', [ActorAvatarController::class, 'npcIndex'])
        ->where('npcId', '[A-Za-z0-9_-]+');

    Route::get('/storybooks', [StorybookController::class, 'index']);
    Route::post('/storybooks/sync', [StorybookController::class, 'syncShelf']);
    Route::delete('/storybooks/bookmarks/{bookmarkId}', [StorybookController::class, 'destroyBookmark'])
        ->where('bookmarkId', '[A-Za-z0-9_-]{1,32}');
    Route::get('/storybooks/{entityType}/{entityId}', [StorybookController::class, 'show'])
        ->whereIn('entityType', ['character', 'npc'])
        ->where('entityId', '[A-Za-z0-9_-]{1,64}');
    Route::put('/storybooks/{entityType}/{entityId}/favorite', [StorybookController::class, 'updateFavorite'])
        ->whereIn('entityType', ['character', 'npc'])
        ->where('entityId', '[A-Za-z0-9_-]{1,64}');
    Route::put('/storybooks/{entityType}/{entityId}/progress', [StorybookController::class, 'updateProgress'])
        ->whereIn('entityType', ['character', 'npc'])
        ->where('entityId', '[A-Za-z0-9_-]{1,64}');
    Route::post('/storybooks/{entityType}/{entityId}/bookmarks', [StorybookController::class, 'storeBookmark'])
        ->whereIn('entityType', ['character', 'npc'])
        ->where('entityId', '[A-Za-z0-9_-]{1,64}');
    Route::patch('/storybooks/chapters/{chapterId}', [StorybookController::class, 'renameChapter'])
        ->where('chapterId', '[A-Za-z0-9_-]{1,32}');

    Route::post('/uploads/presign', [UploadController::class, 'presign']);

    Route::get('/characters', [CharacterController::class, 'index']);
    Route::post('/characters/preview', [CharacterController::class, 'preview']);
    Route::post('/characters', [CharacterController::class, 'store']);
    Route::patch('/characters/{id}', [CharacterController::class, 'update'])
        ->where('id', '[A-Za-z0-9]{10,32}');
    Route::post('/characters/{id}/activate', [CharacterController::class, 'activate'])
        ->where('id', '[A-Za-z0-9]{10,32}');
    Route::post('/characters/{id}/suspected-entries/resolve', [CharacterController::class, 'resolveSuspectedEntry'])
        ->where('id', '[A-Za-z0-9]{10,32}');

    Route::get('/characters/{id}/assets', [EconomyController::class, 'characterAssets'])
        ->where('id', '[A-Za-z0-9]{10,32}');
    Route::match(['post', 'patch', 'put', 'delete'], '/characters/{id}/assets', [EconomyController::class, 'lockedAssetsMutation'])
        ->where('id', '[A-Za-z0-9]{10,32}');
    Route::get('/items/{inventoryId}/timeline', [EconomyController::class, 'itemTimeline'])
        ->where('inventoryId', '[A-Za-z0-9_-]{10,64}');

    Route::get('/characters/{id}/npc-knowledge', [NpcKnowledgeController::class, 'index'])
        ->where('id', '[A-Za-z0-9]{10,32}');
    Route::post('/characters/{id}/npc-knowledge', [NpcKnowledgeController::class, 'store'])
        ->where('id', '[A-Za-z0-9]{10,32}');
    Route::delete('/characters/{id}/npc-knowledge/{knowledgeId}', [NpcKnowledgeController::class, 'destroy'])
        ->where('id', '[A-Za-z0-9]{10,32}')
        ->where('knowledgeId', '[A-Za-z0-9]{10,32}');
});
