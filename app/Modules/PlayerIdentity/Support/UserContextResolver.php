<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Support;

use App\Support\Auth\AppSessionTokenService;
use Illuminate\Http\Request;

final class UserContextResolver
{
    public function __construct(
        private readonly ?AppSessionTokenService $sessionTokens = null,
    ) {}

    /**
     * Resolve the authenticated adventurer's `sub` and display `name` from a cryptographically
     * verified first-party HS256 App Session JWT (Bearer or HttpOnly Cookie), or in local/testing
     * environments from X-User-Sub header.
     */
    public function resolve(Request $request): ?UserContext
    {
        $service = $this->sessionTokens ?? app(AppSessionTokenService::class);
        $token = $service->extractToken($request);

        if ($token !== null) {
            $claims = $service->verify($token);
            if ($claims !== null) {
                $sub = trim((string) ($claims['sub'] ?? ''));
                if ($sub !== '' && mb_strlen($sub) <= 128) {
                    $name = trim((string) ($claims['name'] ?? $claims['email'] ?? ''));

                    return new UserContext(
                        sub: $sub,
                        name: mb_substr($name !== '' ? $name : '無名旅人', 0, 64),
                    );
                }
            }

            // Reject forged/expired/revoked tokens outright; never fall through to X-User-Sub.
            return null;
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
}
