<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Support;

use Illuminate\Http\Request;

final class UserContextResolver
{
    /**
     * Resolve the authenticated adventurer's `sub` and display `name` from a Bearer JWT
     * (Google ID Token) or, in local/testing environments, from X-User-Sub header.
     */
    public function resolve(Request $request): ?UserContext
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '') {
            $decoded = $this->decodeJwtPayload($bearer);
            if ($decoded !== null) {
                $sub = trim((string) ($decoded['sub'] ?? ''));
                if ($sub !== '' && mb_strlen($sub) <= 128) {
                    $name = trim((string) ($decoded['name'] ?? $decoded['email'] ?? ''));
                    return new UserContext(
                        sub: $sub,
                        name: mb_substr($name !== '' ? $name : '無名旅人', 0, 64),
                    );
                }
            }
        }

        if (app()->environment(['local', 'testing'])) {
            $headerSub = trim((string) $request->header('X-User-Sub', ''));
            if ($headerSub !== '' && mb_strlen($headerSub) <= 128) {
                $headerName = trim((string) $request->header('X-User-Name', '無名旅人'));
                return new UserContext(
                    sub: $headerSub,
                    name: mb_substr($headerName !== '' ? $headerName : '無名旅人', 0, 64),
                );
            }
        }

        return null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function decodeJwtPayload(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return null;
        }

        $payloadSegment = strtr($parts[1], '-_', '+/');
        $padding = (4 - (strlen($payloadSegment) % 4)) % 4;
        $decoded = base64_decode($payloadSegment.str_repeat('=', $padding), true);
        if ($decoded === false) {
            return null;
        }

        $json = json_decode($decoded, true);
        if (! is_array($json)) {
            return null;
        }

        return $json;
    }
}
