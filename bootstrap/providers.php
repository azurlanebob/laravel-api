<?php

use App\Modules\ChatHotPath\ChatHotPathServiceProvider;
use App\Modules\MediaStorage\MediaStorageServiceProvider;
use App\Modules\PlayerIdentity\PlayerIdentityServiceProvider;
use App\Modules\World\WorldPackServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    ChatHotPathServiceProvider::class,
    MediaStorageServiceProvider::class,
    PlayerIdentityServiceProvider::class,
    WorldPackServiceProvider::class,
];
