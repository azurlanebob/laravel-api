<?php

declare(strict_types=1);

use App\Modules\ChatHotPath\Http\Controllers\HealthController;
use App\Modules\ChatHotPath\Http\Controllers\MessageController;
use App\Modules\MediaStorage\Http\Controllers\UploadController;
use Illuminate\Support\Facades\Route;

Route::get('/healthz', HealthController::class);

Route::prefix('v1')->group(function (): void {
    Route::get('/rooms/{roomId}/messages', [MessageController::class, 'index'])
        ->where('roomId', '[A-Za-z0-9_-]+');

    Route::post('/uploads/presign', [UploadController::class, 'presign']);
});
