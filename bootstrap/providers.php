<?php

use App\Modules\ChatHotPath\ChatHotPathServiceProvider;
use App\Modules\MediaStorage\MediaStorageServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    ChatHotPathServiceProvider::class,
    MediaStorageServiceProvider::class,
];
