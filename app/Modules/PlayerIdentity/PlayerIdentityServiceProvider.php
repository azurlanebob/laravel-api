<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity;

use App\Modules\PlayerIdentity\Contracts\CreationParserClientInterface;
use App\Modules\PlayerIdentity\Services\HttpCreationParserClient;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use Illuminate\Support\ServiceProvider;

final class PlayerIdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UserContextResolver::class, static fn (): UserContextResolver => new UserContextResolver());
        $this->app->singleton(CreationParserClientInterface::class, HttpCreationParserClient::class);
    }
}
