<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Http\Middleware;

use App\Modules\AdminInspector\Services\GoogleIdTokenVerifier;
use App\Support\Auth\AppSessionTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dual-track Admin authorization gate:
 *  - Track A (Browser Owner): First-party HS256 App Session JWT (Cookie or Bearer) OR Google JWKS RS256,
 *    with real-time email verification against ADMIN_ALLOWED_EMAILS.
 *  - Track B (Antigravity Agent): Constant-time X-Admin-Debug-Key or Bearer ADMIN_DEBUG_API_KEY.
 */
final class AdminOnlyMiddleware
{
    public function __construct(
        private readonly GoogleIdTokenVerifier $verifier,
        private readonly AppSessionTokenService $sessionTokens,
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

        $token = $this->sessionTokens->extractToken($request);
        if ($token !== null) {
            // Primary: First-party HS256 App Session JWT (never trusts static is_admin claim; checks ADMIN_ALLOWED_EMAILS live)
            $appClaims = $this->sessionTokens->verify($token);
            if ($appClaims !== null && $this->verifier->isAllowedAdminEmail((string) ($appClaims['email'] ?? ''))) {
                $request->attributes->set('admin_auth_mode', 'app_jwt');
                $request->attributes->set('admin_email', (string) $appClaims['email']);
                $request->attributes->set('admin_sub', (string) ($appClaims['sub'] ?? ''));

                return $next($request);
            }

            // Compatibility: Cryptographic Google JWKS RS256 ID Token
            $googleClaims = $this->verifier->verify($token);
            if ($googleClaims !== null && $this->verifier->isAllowedAdminEmail((string) ($googleClaims['email'] ?? ''))) {
                $request->attributes->set('admin_auth_mode', 'google_jwks');
                $request->attributes->set('admin_email', (string) $googleClaims['email']);
                $request->attributes->set('admin_sub', (string) ($googleClaims['sub'] ?? ''));

                return $next($request);
            }
        }

        return response()->json([
            'message' => 'Administrator authorization required.',
            'code' => 'ADMIN_FORBIDDEN',
        ], 403);
    }
}
