<?php

declare(strict_types=1);

namespace App\Modules\World;

use App\Modules\World\Services\WorldPackService;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\ServiceProvider;

final class WorldPackServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WorldPackService::class, static function ($app): WorldPackService {
            /** @var CacheRepository $cache */
            $cache = $app['cache']->store();

            return new WorldPackService($cache);
        });
    }
}
