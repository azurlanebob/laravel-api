<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Services;

use App\Modules\PlayerIdentity\Contracts\CreationParserClientInterface;
use App\Modules\PlayerIdentity\Exceptions\CreationParserUnavailableException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class HttpCreationParserClient implements CreationParserClientInterface
{
    public function parseCreation(array $payload): array
    {
        $baseUrl = rtrim((string) config('services.go_chat.base_url', 'http://go-chat:8083'), '/');
        $timeout = max(5, (int) config('services.go_chat.timeout', 20));
        $token = trim((string) config('services.internal.token', ''));

        if ($baseUrl === '' || $token === '') {
            throw new CreationParserUnavailableException;
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders(['X-Internal-Token' => $token])
                ->post("{$baseUrl}/v1/internal/characters/parse-creation", $payload);
        } catch (Throwable $e) {
            throw new CreationParserUnavailableException(
                '吟遊詩人暫時失神，請稍後再試或先以快速旅人手札啟程。',
                'LLM_UNAVAILABLE',
                503,
            );
        }

        if ($response->status() === 503) {
            $msg = (string) ($response->json('message') ?: '吟遊詩人暫時失神，請稍後再試或先以快速旅人手札啟程。');
            throw new CreationParserUnavailableException($msg, 'LLM_UNAVAILABLE', 503);
        }

        if (! $response->successful()) {
            throw new CreationParserUnavailableException(
                '吟遊詩人暫時失神，請稍後再試或先以快速旅人手札啟程。',
                'LLM_UNAVAILABLE',
                503,
            );
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            throw new CreationParserUnavailableException;
        }

        return $data;
    }
}
