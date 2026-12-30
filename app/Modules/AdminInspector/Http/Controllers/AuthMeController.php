<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Http\Controllers;

use App\Modules\AdminInspector\Services\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuthMeController
{
    public function __construct(
        private readonly GoogleIdTokenVerifier $verifier,
    ) {}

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
            ]);
        }

        if ($bearer === null || trim($bearer) === '') {
            return response()->json([
                'authenticated' => false,
                'is_admin' => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        $claims = $this->verifier->verify($bearer);
        if ($claims === null) {
            return response()->json([
                'authenticated' => false,
                'is_admin' => false,
                'message' => 'Invalid or expired Google ID token.',
            ], 401);
        }

        $email = (string) ($claims['email'] ?? '');
        $isAdmin = $this->verifier->isAllowedAdminEmail($email);

        return response()->json([
            'authenticated' => true,
            'is_admin' => $isAdmin,
            'auth_mode' => 'google_jwks',
            'sub' => (string) ($claims['sub'] ?? ''),
            'name' => (string) ($claims['name'] ?? $email),
            'email' => $email,
        ]);
    }
}
