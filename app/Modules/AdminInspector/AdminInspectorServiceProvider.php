<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector;

use App\Modules\AdminInspector\Http\Middleware\AdminOnlyMiddleware;
use App\Modules\AdminInspector\Services\AdminInspectorService;
use App\Modules\AdminInspector\Services\GoogleIdTokenVerifier;
use App\Support\Auth\AppSessionTokenService;
use Illuminate\Support\ServiceProvider;

final class AdminInspectorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AppSessionTokenService::class, static fn (): AppSessionTokenService => new AppSessionTokenService());
        $this->app->singleton(GoogleIdTokenVerifier::class, static fn (): GoogleIdTokenVerifier => new GoogleIdTokenVerifier());
        $this->app->singleton(AdminOnlyMiddleware::class, static function ($app): AdminOnlyMiddleware {
            return new AdminOnlyMiddleware(
                $app->make(GoogleIdTokenVerifier::class),
                $app->make(AppSessionTokenService::class),
            );
        });
        $this->app->singleton(AdminInspectorService::class, static fn (): AdminInspectorService => new AdminInspectorService());
    }
}
