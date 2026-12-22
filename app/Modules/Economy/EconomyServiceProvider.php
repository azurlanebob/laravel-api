<?php

declare(strict_types=1);

namespace App\Modules\Economy;

use App\Modules\Economy\Services\EconomyService;
use App\Modules\World\Services\WorldPackService;
use App\Support\Tracing\OtlpTracer;
use Illuminate\Support\ServiceProvider;

final class EconomyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(EconomyService::class, static function ($app): EconomyService {
            return new EconomyService(
                $app->make(OtlpTracer::class),
                $app->make(WorldPackService::class),
            );
        });
    }
}
