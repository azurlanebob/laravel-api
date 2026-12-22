<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Contracts;

interface CreationParserClientInterface
{
    /**
     * Delegate natural-language character creation parsing to go-chat internal LLM pipeline.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function parseCreation(array $payload): array;
}
