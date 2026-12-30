<?php

declare(strict_types=1);

namespace App\Modules\AdminInspector\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cryptographic Google ID Token verifier using Google OAuth2 JWKS (RS256).
 * Strictly enforces signature, iss, aud === GOOGLE_CLIENT_ID, exp, and email_verified === true.
 */
final class GoogleIdTokenVerifier
{
    private const string JWKS_CACHE_KEY = 'admin:google_jwks:v3';

    private const int DEFAULT_CACHE_TTL_SECONDS = 1800;

    /**
     * Verify a Google ID Token cryptographically and return claims if valid.
     *
     * @return ?array<string, mixed>
     */
    public function verify(string $idToken): ?array
    {
        $parts = explode('.', trim($idToken));
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $headerJson = $this->base64UrlDecode($headerB64);
        $payloadJson = $this->base64UrlDecode($payloadB64);
        $signature = $this->base64UrlDecode($signatureB64);

        if ($headerJson === null || $payloadJson === null || $signature === null) {
            return null;
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);
        if (! is_array($header) || ! is_array($claims)) {
            return null;
        }

        if (($header['alg'] ?? null) !== 'RS256') {
            return null;
        }

        $kid = trim((string) ($header['kid'] ?? ''));
        if ($kid === '') {
            return null;
        }

        $clientId = trim((string) config('services.google.client_id', ''));
        if ($clientId === '') {
            return null;
        }

        $jwk = $this->findJwkByKid($kid, false);
        if ($jwk === null) {
            $jwk = $this->findJwkByKid($kid, true);
        }
        if ($jwk === null) {
            return null;
        }

        $pem = $this->jwkToPem($jwk);
        if ($pem === null) {
            return null;
        }

        $verified = openssl_verify(
            $headerB64.'.'.$payloadB64,
            $signature,
            $pem,
            OPENSSL_ALGO_SHA256,
        );
        if ($verified !== 1) {
            return null;
        }

        $iss = trim((string) ($claims['iss'] ?? ''));
        if (! in_array($iss, ['https://accounts.google.com', 'accounts.google.com'], true)) {
            return null;
        }

        $aud = trim((string) ($claims['aud'] ?? ''));
        if ($aud === '' || ! hash_equals($clientId, $aud)) {
            return null;
        }

        $exp = $claims['exp'] ?? null;
        if (! is_numeric($exp) || (int) $exp <= time()) {
            return null;
        }

        $emailVerified = $claims['email_verified'] ?? false;
        if ($emailVerified !== true && $emailVerified !== 'true' && $emailVerified !== 1) {
            return null;
        }

        $email = mb_strtolower(trim((string) ($claims['email'] ?? '')));
        if ($email === '') {
            return null;
        }

        $claims['email'] = $email;

        return $claims;
    }

    public function isAllowedAdminEmail(string $email): bool
    {
        $normalized = mb_strtolower(trim($email));
        if ($normalized === '') {
            return false;
        }

        /** @var list<string> $allowed */
        $allowed = (array) config('services.admin.allowed_emails', []);
        foreach ($allowed as $candidate) {
            $clean = mb_strtolower(trim((string) $candidate));
            if ($clean !== '' && hash_equals($clean, $normalized)) {
                return true;
            }
        }

        return false;
    }

    public function matchesDebugApiKey(?string $candidate): bool
    {
        $expected = trim((string) config('services.admin.debug_api_key', ''));
        $provided = trim((string) ($candidate ?? ''));

        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }

    /**
     * @return ?array<string, mixed>
     */
    private function findJwkByKid(string $kid, bool $forceRefresh): ?array
    {
        $jwks = $this->loadJwks($forceRefresh);
        foreach ($jwks as $key) {
            if (is_array($key) && (string) ($key['kid'] ?? '') === $kid && (string) ($key['kty'] ?? '') === 'RSA') {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadJwks(bool $forceRefresh): array
    {
        if (! $forceRefresh) {
            $cached = Cache::get(self::JWKS_CACHE_KEY);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }

        $url = trim((string) config('services.google.jwks_url', 'https://www.googleapis.com/oauth2/v3/certs'));
        if ($url === '') {
            return [];
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get($url);
            if (! $response->successful()) {
                return [];
            }
            $data = $response->json();
            $keys = is_array($data['keys'] ?? null) ? array_values($data['keys']) : [];
            if ($keys === []) {
                return [];
            }

            $ttl = $this->parseCacheControlMaxAge((string) $response->header('Cache-Control'));
            Cache::put(self::JWKS_CACHE_KEY, $keys, $ttl);

            return $keys;
        } catch (\Throwable) {
            return [];
        }
    }

    private function parseCacheControlMaxAge(string $header): int
    {
        if (preg_match('/max-age=(\d+)/i', $header, $matches) === 1) {
            $maxAge = (int) $matches[1];
            if ($maxAge > 60) {
                return min($maxAge, 3600);
            }
        }

        return self::DEFAULT_CACHE_TTL_SECONDS;
    }

    /**
     * Convert RSA JWK (n, e) into an X.509 SubjectPublicKeyInfo PEM string.
     *
     * @param  array<string, mixed>  $jwk
     */
    private function jwkToPem(array $jwk): ?string
    {
        $nRaw = $this->base64UrlDecode((string) ($jwk['n'] ?? ''));
        $eRaw = $this->base64UrlDecode((string) ($jwk['e'] ?? ''));
        if ($nRaw === null || $eRaw === null || $nRaw === '' || $eRaw === '') {
            return null;
        }

        $modulus = $this->asn1Integer($nRaw);
        $exponent = $this->asn1Integer($eRaw);
        $rsaPublicKey = $this->asn1Sequence($modulus.$exponent);

        // rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
        $algorithmId = $this->asn1Sequence(
            "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00"
        );
        $subjectPublicKey = "\x03".$this->asn1Length(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $spki = $this->asn1Sequence($algorithmId.$subjectPublicKey);

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($spki), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private function asn1Integer(string $unsignedBytes): string
    {
        if (ord($unsignedBytes[0]) > 0x7F) {
            $unsignedBytes = "\x00".$unsignedBytes;
        }

        return "\x02".$this->asn1Length(strlen($unsignedBytes)).$unsignedBytes;
    }

    private function asn1Sequence(string $content): string
    {
        return "\x30".$this->asn1Length(strlen($content)).$content;
    }

    private function asn1Length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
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
