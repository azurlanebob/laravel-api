<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Http\Controllers;

use App\Modules\AdminInspector\Services\GoogleIdTokenVerifier;
use App\Support\Auth\AppSessionTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuthMeController
{
    public function __construct(
        private readonly GoogleIdTokenVerifier $verifier,
        private readonly AppSessionTokenService $sessionTokens,
    ) {}

    /**
     * POST /v1/auth/google
     * Cryptographically verify Google GIS id_token via Google JWKS once, then issue a long-lived
     * first-party HS256 JWT (set via HttpOnly Cookie + returned for Bearer clients).
     */
    public function loginWithGoogle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_token' => ['required', 'string', 'min:10', 'max:8192'],
        ]);

        if (! $this->sessionTokens->isConfigured()) {
            return response()->json([
                'authenticated' => false,
                'is_admin' => false,
                'message' => 'Authentication signing secret is not configured.',
                'code' => 'AUTH_NOT_CONFIGURED',
            ], 503);
        }

        $claims = $this->verifier->verify((string) $validated['id_token']);
        if ($claims === null) {
            return response()->json([
                'authenticated' => false,
                'is_admin' => false,
                'message' => 'Invalid or expired Google ID token.',
                'code' => 'INVALID_GOOGLE_TOKEN',
            ], 401);
        }

        $sub = trim((string) ($claims['sub'] ?? ''));
        $email = mb_strtolower(trim((string) ($claims['email'] ?? '')));
        $name = trim((string) ($claims['name'] ?? $email));
        $picture = trim((string) ($claims['picture'] ?? ''));

        if ($sub === '') {
            return response()->json([
                'authenticated' => false,
                'is_admin' => false,
                'message' => 'Google token missing subject identifier.',
                'code' => 'INVALID_GOOGLE_TOKEN',
            ], 401);
        }

        $issued = $this->sessionTokens->issue([
            'sub' => $sub,
            'email' => $email,
            'name' => $name,
            'picture' => $picture,
        ]);

        $isAdmin = $this->verifier->isAllowedAdminEmail($email);

        return response()->json([
            'authenticated' => true,
            'is_admin' => $isAdmin,
            'auth_mode' => 'app_jwt',
            'access_token' => $issued['token'],
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $issued['exp']),
            'user' => [
                'sub' => $sub,
                'name' => $name !== '' ? $name : '無名旅人',
                'email' => $email,
                'picture' => $picture,
            ],
        ])->withCookie($this->sessionTokens->makeCookie($request, $issued['token'], $issued['exp']));
    }

    /**
     * POST /v1/auth/logout
     * Revoke current App Session JWT in shared Redis DB 1 (`auth:revoked:{jti}`) and clear HttpOnly Cookie.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $this->sessionTokens->extractToken($request);
        if ($token !== null) {
            $claims = $this->sessionTokens->verify($token, null, false);
            if ($claims !== null) {
                $this->sessionTokens->revoke(
                    (string) ($claims['jti'] ?? ''),
                    (int) ($claims['exp'] ?? (time() + 3600)),
                );
            }
        }

        return response()->json([
            'authenticated' => false,
            'logged_out' => true,
        ])->withCookie($this->sessionTokens->makeClearCookie($request));
    }

    /**
     * GET /v1/auth/me
     * Verify current session (Debug API Key, App Session JWT via Cookie/Bearer with sliding renewal,
     * or Google ID Token fallback) and compute `is_admin` dynamically against ADMIN_ALLOWED_EMAILS.
     */
    public function show(Request $request): JsonResponse
    {
        $debugHeader = $request->header('X-Admin-Debug-Key');
        $bearer = $request->bearerToken();

        if ($this->verifier->matchesDebugApiKey(is_string($debugHeader) ? $debugHeader : null)
            || $this->verifier->matchesDebugApiKey($bearer)) {
            return response()->json([
                'authenticated' => true,
                'is_admin' => true,
                'auth_mode' => 'debug_key',
                'sub' => 'admin-debug-agent',
                'name' => 'Antigravity Debug Agent',
                'email' => null,
                'picture' => '',
            ]);
        }

        $token = $this->sessionTokens->extractToken($request);
        if ($token === null) {
            return response()->json([
                'authenticated' => false,
                'is_admin' => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        // Primary track: First-party long-lived HS256 App Session JWT
        $appClaims = $this->sessionTokens->verify($token);
        if ($appClaims !== null) {
            $email = (string) ($appClaims['email'] ?? '');
            $isAdmin = $this->verifier->isAllowedAdminEmail($email);
            $exp = (int) ($appClaims['exp'] ?? 0);

            $payload = [
                'authenticated' => true,
                'is_admin' => $isAdmin,
                'auth_mode' => 'app_jwt',
                'sub' => (string) ($appClaims['sub'] ?? ''),
                'name' => (string) ($appClaims['name'] ?? $email),
                'email' => $email,
                'picture' => (string) ($appClaims['picture'] ?? ''),
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $exp),
            ];

            // Sliding window auto-renewal when remaining lifetime < 50% and within 30d absolute cap
            if ($this->sessionTokens->shouldRefresh($appClaims)) {
                $authTime = (int) ($appClaims['auth_time'] ?? ($appClaims['iat'] ?? time()));
                $refreshed = $this->sessionTokens->issue([
                    'sub' => $payload['sub'],
                    'email' => $payload['email'],
                    'name' => $payload['name'],
                    'picture' => $payload['picture'],
                ], $authTime);

                $payload['access_token'] = $refreshed['token'];
                $payload['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', $refreshed['exp']);
                $payload['refreshed'] = true;

                return response()->json($payload)
                    ->withCookie($this->sessionTokens->makeCookie($request, $refreshed['token'], $refreshed['exp']));
            }

            return response()->json($payload);
        }

        // Compatibility track: Cryptographic Google JWKS RS256 ID Token
        $googleClaims = $this->verifier->verify($token);
        if ($googleClaims !== null) {
            $email = (string) ($googleClaims['email'] ?? '');
            $isAdmin = $this->verifier->isAllowedAdminEmail($email);

            return response()->json([
                'authenticated' => true,
                'is_admin' => $isAdmin,
                'auth_mode' => 'google_jwks',
                'sub' => (string) ($googleClaims['sub'] ?? ''),
                'name' => (string) ($googleClaims['name'] ?? $email),
                'email' => $email,
                'picture' => (string) ($googleClaims['picture'] ?? ''),
            ]);
        }

        return response()->json([
            'authenticated' => false,
            'is_admin' => false,
            'message' => 'Invalid, expired, or revoked authentication token.',
        ], 401);
    }
}
