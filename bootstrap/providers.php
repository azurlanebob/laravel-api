<?php

use App\Modules\AdminInspector\AdminInspectorServiceProvider;
use App\Modules\ChatHotPath\ChatHotPathServiceProvider;
use App\Modules\Economy\EconomyServiceProvider;
use App\Modules\MediaStorage\MediaStorageServiceProvider;
use App\Modules\PlayerIdentity\PlayerIdentityServiceProvider;
use App\Modules\Storybook\StorybookServiceProvider;
use App\Modules\World\WorldPackServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    AdminInspectorServiceProvider::class,
    ChatHotPathServiceProvider::class,
    EconomyServiceProvider::class,
    MediaStorageServiceProvider::class,
    PlayerIdentityServiceProvider::class,
    StorybookServiceProvider::class,
    WorldPackServiceProvider::class,
];
