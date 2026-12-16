<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Support;

final readonly class UserContext
{
    public function __construct(
        public string $sub,
        public string $name,
    ) {}
}
