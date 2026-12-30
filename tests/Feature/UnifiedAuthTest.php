<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Auth\AppSessionTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UnifiedAuthTest extends TestCase
{
    use RefreshDatabase;

    private string $privateKeyPem = '';

    /** @var array<string, mixed> */
    private array $jwk = [];

    private const string TEST_CLIENT_ID = 'test-google-client-id.apps.googleusercontent.com';

    private const string TEST_KID = 'test-auth-rsa-kid-1';

    private const string TEST_ADMIN_EMAIL = 'owner@example.com';

    private const string TEST_JWT_SECRET = 'test-app-auth-jwt-secret-key-at-least-32-bytes';

    private const string TEST_DEBUG_KEY = 'agent-debug-key-bob57-secret';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $res = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($res);

        $exported = openssl_pkey_export($res, $privPem);
        $this->assertTrue($exported);
        $this->privateKeyPem = (string) $privPem;

        $details = openssl_pkey_get_details($res);
        $this->assertIsArray($details);
        $this->jwk = [
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => self::TEST_KID,
            'n' => $this->base64UrlEncode((string) $details['rsa']['n']),
            'e' => $this->base64UrlEncode((string) $details['rsa']['e']),
        ];

        config([
            'services.google.client_id' => self::TEST_CLIENT_ID,
            'services.google.jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs',
            'services.admin.allowed_emails' => [self::TEST_ADMIN_EMAIL],
            'services.admin.debug_api_key' => self::TEST_DEBUG_KEY,
            'services.auth.jwt_secret' => self::TEST_JWT_SECRET,
            'services.auth.cookie_name' => 'tw_session',
            'services.auth.ttl_days' => 14,
            'services.auth.max_lifetime_days' => 30,
        ]);

        Http::fake([
            'https://www.googleapis.com/oauth2/v3/certs' => Http::response([
                'keys' => [$this->jwk],
            ], 200, ['Cache-Control' => 'public, max-age=1800']),
        ]);
    }

    public function test_google_login_exchanges_id_token_for_long_lived_jwt_and_httponly_cookie(): void
    {
        $googleIdToken = $this->signGoogleJwt([
            'iss' => 'https://accounts.google.com',
            'aud' => self::TEST_CLIENT_ID,
            'sub' => 'google-admin-sub-1',
            'name' => 'Bob Owner',
            'email' => self::TEST_ADMIN_EMAIL,
            'email_verified' => true,
            'picture' => 'https://example.com/avatar.png',
            'exp' => time() + 3600,
        ]);

        $loginRes = $this->postJson('/v1/auth/google', [
            'id_token' => $googleIdToken,
        ]);

        $loginRes
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => true,
                'auth_mode' => 'app_jwt',
                'user' => [
                    'sub' => 'google-admin-sub-1',
                    'name' => 'Bob Owner',
                    'email' => self::TEST_ADMIN_EMAIL,
                    'picture' => 'https://example.com/avatar.png',
                ],
            ])
            ->assertCookie('tw_session');

        $accessToken = (string) $loginRes->json('access_token');
        $this->assertNotSame('', $accessToken);

        // Verify /v1/auth/me works with Bearer token
        $this->withToken($accessToken)
            ->getJson('/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => true,
                'auth_mode' => 'app_jwt',
                'sub' => 'google-admin-sub-1',
                'email' => self::TEST_ADMIN_EMAIL,
            ]);

        // Verify /v1/auth/me & /v1/admin/* & /v1/characters work with HttpOnly Cookie
        $this->withUnencryptedCookie('tw_session', $accessToken)
            ->getJson('/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('is_admin', true);

        $this->withUnencryptedCookie('tw_session', $accessToken)
            ->getJson('/v1/admin/inspector/npcs')
            ->assertOk();

        $this->withUnencryptedCookie('tw_session', $accessToken)
            ->getJson('/v1/characters')
            ->assertOk();
    }

    public function test_forged_and_tampered_tokens_are_rejected_across_admin_me_and_player_apis(): void
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = $this->base64UrlEncode(json_encode([
            'iss' => AppSessionTokenService::ISSUER,
            'aud' => AppSessionTokenService::AUDIENCE,
            'sub' => 'forged-sub',
            'email' => self::TEST_ADMIN_EMAIL,
            'name' => 'Forged Admin',
            'jti' => 'forged-jti-1',
            'iat' => time(),
            'exp' => time() + 86400,
        ], JSON_THROW_ON_ERROR));
        $wrongSig = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", 'wrong-secret-key', true));
        $forgedJwt = "{$header}.{$payload}.{$wrongSig}";

        $this->withToken($forgedJwt)->getJson('/v1/auth/me')->assertStatus(401);
        $this->withToken($forgedJwt)->getJson('/v1/admin/inspector/npcs')->assertStatus(403);
        $this->withToken($forgedJwt)->getJson('/v1/characters')->assertStatus(401);
        $this->withToken($forgedJwt)->postJson('/v1/uploads/presign', [
            'folder' => 'npcs',
            'content_type' => 'image/jpeg',
        ])->assertStatus(401);

        // Forged Google ID token to /v1/auth/google must be rejected
        $this->postJson('/v1/auth/google', [
            'id_token' => $forgedJwt,
        ])->assertStatus(401);
    }

    public function test_logout_revokes_token_immediately_while_debug_key_keeps_working(): void
    {
        /** @var AppSessionTokenService $svc */
        $svc = app(AppSessionTokenService::class);
        $issued = $svc->issue([
            'sub' => 'admin-sub-logout',
            'email' => self::TEST_ADMIN_EMAIL,
            'name' => 'Owner',
        ]);
        $token = $issued['token'];

        // Active before logout
        $this->withToken($token)->getJson('/v1/auth/me')->assertOk();
        $this->withToken($token)->getJson('/v1/admin/inspector/npcs')->assertOk();
        $this->withToken($token)->getJson('/v1/characters')->assertOk();

        // Logout revokes jti and clears cookie
        $this->withToken($token)
            ->postJson('/v1/auth/logout')
            ->assertOk()
            ->assertJson(['authenticated' => false, 'logged_out' => true])
            ->assertCookieExpired('tw_session');

        // Old token immediately fails everywhere
        $this->withToken($token)->getJson('/v1/auth/me')->assertStatus(401);
        $this->withToken($token)->getJson('/v1/admin/inspector/npcs')->assertStatus(403);
        $this->withToken($token)->getJson('/v1/characters')->assertStatus(401);

        // Agent debug key remains unaffected
        $this->withHeaders(['X-Admin-Debug-Key' => self::TEST_DEBUG_KEY])
            ->getJson('/v1/admin/inspector/npcs')
            ->assertOk();
    }

    public function test_admin_whitelist_is_evaluated_dynamically_and_sliding_renewal_refreshes_token(): void
    {
        /** @var AppSessionTokenService $svc */
        $svc = app(AppSessionTokenService::class);

        // Issue a token that was created 10 days ago (remaining 4 days < 7 days half window)
        $tenDaysAgo = time() - (10 * 86400);
        $issued = $svc->issue([
            'sub' => 'sliding-user-1',
            'email' => self::TEST_ADMIN_EMAIL,
            'name' => 'Sliding Owner',
        ], $tenDaysAgo, $tenDaysAgo);

        // Sliding renewal should refresh token and set new cookie
        $meRes = $this->withToken($issued['token'])->getJson('/v1/auth/me');
        $meRes
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => true,
                'refreshed' => true,
            ])
            ->assertCookie('tw_session');

        $refreshedToken = (string) $meRes->json('access_token');
        $this->assertNotSame('', $refreshedToken);
        $this->assertNotSame($issued['token'], $refreshedToken);

        // Remove email from ADMIN_ALLOWED_EMAILS -> admin access MUST immediately drop even with valid token
        config(['services.admin.allowed_emails' => ['someone-else@example.com']]);

        $this->withToken($refreshedToken)
            ->getJson('/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => false,
            ]);

        $this->withToken($refreshedToken)
            ->getJson('/v1/admin/inspector/npcs')
            ->assertStatus(403);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signGoogleJwt(array $claims): string
    {
        $headerB64 = $this->base64UrlEncode(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => self::TEST_KID,
        ], JSON_THROW_ON_ERROR));
        $payloadB64 = $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));

        $signature = '';
        $ok = openssl_sign("{$headerB64}.{$payloadB64}", $signature, $this->privateKeyPem, OPENSSL_ALGO_SHA256);
        $this->assertTrue($ok);

        return "{$headerB64}.{$payloadB64}.".$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
