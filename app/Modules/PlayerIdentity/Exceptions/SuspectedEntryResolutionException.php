<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Exceptions;

use RuntimeException;

final class SuspectedEntryResolutionException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 403,
    ) {
        parent::__construct($message);
    }
}
