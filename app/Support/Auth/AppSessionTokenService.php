<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * First-party long-lived HS256 JWT session manager shared between laravel-api and go-chat.
 *
 * Security invariants:
 * - Signed with APP_AUTH_JWT_SECRET from Infisical (never hardcoded).
 * - Issued ONLY after cryptographic Google JWKS RS256 verification.
 * - Supports 14-day sliding window renewal capped at 30-day absolute lifetime (auth_time).
 * - Instant cross-service logout revocation via Redis Sentinel DB 1 raw key `auth:revoked:{jti}`.
 * - Dual-track transport: HttpOnly Cookie (`tw_session`, `.azurlane.uk`) + `Authorization: Bearer`.
 */
final class AppSessionTokenService
{
    public const string ISSUER = 'taleweaving-auth';

    public const string AUDIENCE = 'taleweaving-app';

    private const string REVOKED_KEY_PREFIX = 'auth:revoked:';

    public function isConfigured(): bool
    {
        return $this->secret() !== '';
    }

    public function cookieName(): string
    {
        $name = trim((string) config('services.auth.cookie_name', 'tw_session'));

        return $name !== '' ? $name : 'tw_session';
    }

    public function ttlSeconds(): int
    {
        $days = max(1, (int) config('services.auth.ttl_days', 14));

        return $days * 86400;
    }

    public function maxLifetimeSeconds(): int
    {
        $days = max(1, (int) config('services.auth.max_lifetime_days', 30));

        return max($this->ttlSeconds(), $days * 86400);
    }

    /**
     * Issue a signed HS256 App Session JWT.
     *
     * @param  array{sub: string, email?: string, name?: string, picture?: string}  $userClaims
     * @return array{token: string, jti: string, iat: int, exp: int, auth_time: int}
     */
    public function issue(array $userClaims, ?int $authTime = null, ?int $now = null): array
    {
        $secret = $this->secret();
        if ($secret === '') {
            throw new \RuntimeException('APP_AUTH_JWT_SECRET is not configured.');
        }

        $issuedAt = $now ?? time();
        $originAuthTime = $authTime ?? $issuedAt;
        $maxExp = $originAuthTime + $this->maxLifetimeSeconds();
        $exp = min($issuedAt + $this->ttlSeconds(), $maxExp);
        $jti = strtolower((string) Str::ulid());

        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];

        $payload = [
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => trim((string) ($userClaims['sub'] ?? '')),
            'email' => mb_strtolower(trim((string) ($userClaims['email'] ?? ''))),
            'name' => trim((string) ($userClaims['name'] ?? '')),
            'picture' => trim((string) ($userClaims['picture'] ?? '')),
            'jti' => $jti,
            'iat' => $issuedAt,
            'exp' => $exp,
            'auth_time' => $originAuthTime,
        ];

        $headerB64 = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadB64 = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signingInput = "{$headerB64}.{$payloadB64}";
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $token = "{$signingInput}.".$this->base64UrlEncode($signature);

        return [
            'token' => $token,
            'jti' => $jti,
            'iat' => $issuedAt,
            'exp' => $exp,
            'auth_time' => $originAuthTime,
        ];
    }

    /**
     * Cryptographically verify an HS256 App Session JWT and check revocation blacklist.
     *
     * @return ?array<string, mixed>
     */
    public function verify(string $token, ?int $now = null, bool $checkRevocation = true): ?array
    {
        $secret = $this->secret();
        if ($secret === '') {
            return null;
        }

        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $headerJson = $this->base64UrlDecode($headerB64);
        $payloadJson = $this->base64UrlDecode($payloadB64);
        $providedSig = $this->base64UrlDecode($signatureB64);

        if ($headerJson === null || $payloadJson === null || $providedSig === null) {
            return null;
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);
        if (! is_array($header) || ! is_array($claims)) {
            return null;
        }

        if (($header['alg'] ?? null) !== 'HS256') {
            return null;
        }

        $expectedSig = hash_hmac('sha256', "{$headerB64}.{$payloadB64}", $secret, true);
        if (! hash_equals($expectedSig, $providedSig)) {
            return null;
        }

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            return null;
        }

        if (($claims['aud'] ?? null) !== self::AUDIENCE) {
            return null;
        }

        $current = $now ?? time();
        $exp = $claims['exp'] ?? null;
        if (! is_numeric($exp) || (int) $exp <= $current) {
            return null;
        }

        $authTime = $claims['auth_time'] ?? ($claims['iat'] ?? null);
        if (is_numeric($authTime) && ((int) $authTime + $this->maxLifetimeSeconds()) <= $current) {
            return null;
        }

        $sub = trim((string) ($claims['sub'] ?? ''));
        $jti = trim((string) ($claims['jti'] ?? ''));
        if ($sub === '' || mb_strlen($sub) > 128 || $jti === '') {
            return null;
        }

        if ($checkRevocation && $this->isRevoked($jti)) {
            return null;
        }

        $claims['sub'] = $sub;
        $claims['email'] = mb_strtolower(trim((string) ($claims['email'] ?? '')));
        $claims['jti'] = $jti;

        return $claims;
    }

    /**
     * Determine whether a valid App Session JWT should be silently refreshed (sliding window).
     *
     * @param  array<string, mixed>  $claims
     */
    public function shouldRefresh(array $claims, ?int $now = null): bool
    {
        $current = $now ?? time();
        $exp = (int) ($claims['exp'] ?? 0);
        $authTime = (int) ($claims['auth_time'] ?? ($claims['iat'] ?? $current));
        $maxExp = $authTime + $this->maxLifetimeSeconds();

        if ($exp >= $maxExp) {
            return false;
        }

        $remaining = $exp - $current;
        $halfWindow = (int) floor($this->ttlSeconds() / 2);

        return $remaining > 0 && $remaining < $halfWindow;
    }

    /**
     * Extract token from Authorization Bearer header or HttpOnly session cookie.
     */
    public function extractToken(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }

        $cookieVal = $request->cookie($this->cookieName());
        if (is_string($cookieVal) && trim($cookieVal) !== '') {
            return trim($cookieVal);
        }

        return null;
    }

    /**
     * Revoke a token by jti in shared Redis DB 1 (unprefixed) so both laravel-api and go-chat reject it immediately.
     */
    public function revoke(string $jti, int $exp, ?int $now = null): void
    {
        $cleanJti = trim($jti);
        if ($cleanJti === '') {
            return;
        }

        $ttl = max(60, $exp - ($now ?? time()));
        $key = self::REVOKED_KEY_PREFIX.$cleanJti;

        // Always mark in Laravel Cache (for testing/array store and local fast-path)
        Cache::put($key, '1', $ttl);

        if ($this->shouldUseSharedRedis()) {
            try {
                Redis::connection('auth')->setex($key, $ttl, '1');
            } catch (\Throwable) {
                // Graceful fallback to Cache when Redis is unreachable in local/dev
            }
        }
    }

    public function isRevoked(string $jti): bool
    {
        $cleanJti = trim($jti);
        if ($cleanJti === '') {
            return false;
        }

        $key = self::REVOKED_KEY_PREFIX.$cleanJti;
        if (Cache::get($key) !== null) {
            return true;
        }

        if ($this->shouldUseSharedRedis()) {
            try {
                return (bool) Redis::connection('auth')->exists($key);
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    public function makeCookie(Request $request, string $token, int $exp): Cookie
    {
        $domain = $this->resolveCookieDomain($request);
        $secure = $this->isSecureCookie($request);

        return Cookie::create($this->cookieName())
            ->withValue($token)
            ->withExpires($exp)
            ->withPath('/')
            ->withDomain($domain)
            ->withSecure($secure)
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    public function makeClearCookie(Request $request): Cookie
    {
        $domain = $this->resolveCookieDomain($request);
        $secure = $this->isSecureCookie($request);

        return Cookie::create($this->cookieName())
            ->withValue('')
            ->withExpires(time() - 3600)
            ->withPath('/')
            ->withDomain($domain)
            ->withSecure($secure)
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    private function resolveCookieDomain(Request $request): ?string
    {
        $configured = trim((string) config('services.auth.cookie_domain', ''));
        if ($configured !== '') {
            return $configured;
        }

        $host = strtolower(trim($request->getHost()));
        if ($host === 'azurlane.uk' || str_ends_with($host, '.azurlane.uk')) {
            return '.azurlane.uk';
        }

        return null;
    }

    private function isSecureCookie(Request $request): bool
    {
        if ($request->isSecure()) {
            return true;
        }

        $forwardedProto = strtolower(trim((string) $request->header('X-Forwarded-Proto', '')));
        if ($forwardedProto === 'https') {
            return true;
        }

        $host = strtolower(trim($request->getHost()));
        if ($host === 'azurlane.uk' || str_ends_with($host, '.azurlane.uk')) {
            return true;
        }

        return app()->environment('production');
    }

    private function shouldUseSharedRedis(): bool
    {
        return ! app()->environment('testing');
    }

    private function secret(): string
    {
        return trim((string) config('services.auth.jwt_secret', ''));
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $input): ?string
    {
        if ($input === '') {
            return null;
        }
        $b64 = strtr($input, '-_', '+/');
        $padding = (4 - (strlen($b64) % 4)) % 4;
        $decoded = base64_decode($b64.str_repeat('=', $padding), true);

        return $decoded === false ? null : $decoded;
    }
}
