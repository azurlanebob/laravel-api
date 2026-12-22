<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Exceptions;

use RuntimeException;

final class CreationParserUnavailableException extends RuntimeException
{
    public function __construct(
        string $message = '吟遊詩人暫時失神，請稍後再試或先以快速旅人手札啟程。',
        public readonly string $errorCode = 'LLM_UNAVAILABLE',
        public readonly int $httpStatus = 503,
    ) {
        parent::__construct($message);
    }
}
