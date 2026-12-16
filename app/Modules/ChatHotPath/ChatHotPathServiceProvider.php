<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath;

use App\Modules\ChatHotPath\Contracts\MessageCacheInterface;
use App\Modules\ChatHotPath\Contracts\MessageRepositoryInterface;
use App\Modules\ChatHotPath\Repositories\RedisMessageCache;
use App\Modules\ChatHotPath\Repositories\TiDbMessageRepository;
use App\Support\Tracing\OtlpTracer;
use Illuminate\Support\ServiceProvider;

final class ChatHotPathServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped per HTTP request so Swoole Octane never leaks trace state across requests
        $this->app->scoped(OtlpTracer::class, static fn (): OtlpTracer => new OtlpTracer());
        $this->app->bind(MessageRepositoryInterface::class, TiDbMessageRepository::class);
        $this->app->bind(MessageCacheInterface::class, RedisMessageCache::class);
    }
}
