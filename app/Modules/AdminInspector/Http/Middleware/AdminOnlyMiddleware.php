<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Http\Middleware;

use App\Modules\AdminInspector\Services\GoogleIdTokenVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dual-track Admin authorization gate:
 *  - Track A (Browser Owner): Cryptographic Google JWKS RS256 verification + email in ADMIN_ALLOWED_EMAILS.
 *  - Track B (Antigravity Agent): Constant-time X-Admin-Debug-Key or Bearer ADMIN_DEBUG_API_KEY.
 */
final class AdminOnlyMiddleware
{
    public function __construct(
        private readonly GoogleIdTokenVerifier $verifier,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $debugHeader = $request->header('X-Admin-Debug-Key');
        $bearer = $request->bearerToken();

        if ($this->verifier->matchesDebugApiKey(is_string($debugHeader) ? $debugHeader : null)
            || $this->verifier->matchesDebugApiKey($bearer)) {
            $request->attributes->set('admin_auth_mode', 'debug_key');
            $request->attributes->set('admin_email', null);

            return $next($request);
        }

        if ($bearer !== null && trim($bearer) !== '') {
            $claims = $this->verifier->verify($bearer);
            if ($claims !== null && $this->verifier->isAllowedAdminEmail((string) ($claims['email'] ?? ''))) {
                $request->attributes->set('admin_auth_mode', 'google_jwks');
                $request->attributes->set('admin_email', (string) $claims['email']);
                $request->attributes->set('admin_sub', (string) ($claims['sub'] ?? ''));

                return $next($request);
            }
        }

        return response()->json([
            'message' => 'Administrator authorization required.',
            'code' => 'ADMIN_FORBIDDEN',
        ], 403);
    }
}
