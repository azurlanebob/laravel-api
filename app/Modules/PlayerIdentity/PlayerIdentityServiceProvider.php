<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity;

use App\Modules\PlayerIdentity\Contracts\CreationParserClientInterface;
use App\Modules\PlayerIdentity\Services\HttpCreationParserClient;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use App\Support\Auth\AppSessionTokenService;
use Illuminate\Support\ServiceProvider;

final class PlayerIdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UserContextResolver::class, static function ($app): UserContextResolver {
            return new UserContextResolver($app->make(AppSessionTokenService::class));
        });
        $this->app->singleton(CreationParserClientInterface::class, HttpCreationParserClient::class);
    }
}
