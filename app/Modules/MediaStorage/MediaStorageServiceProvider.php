<?php

declare(strict_types=1);

namespace App\Modules\MediaStorage;

use App\Modules\MediaStorage\Contracts\ObjectStorageInterface;
use App\Modules\MediaStorage\Services\CloudflareR2Storage;
use Illuminate\Support\ServiceProvider;

final class MediaStorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ObjectStorageInterface::class, CloudflareR2Storage::class);
    }
}
