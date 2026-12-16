<?php

declare(strict_types=1);

namespace App\Modules\MediaStorage\Services;

use App\Modules\MediaStorage\Contracts\ObjectStorageInterface;
use App\Support\Tracing\OtlpTracer;
use RuntimeException;

/**
 * Pure-PHP AWS Signature Version 4 S3-compatible Presigned URL generator for Cloudflare R2.
 * Zero heavy SDK dependencies, Swoole-safe, and compatible with R2 / AWS S3 / MinIO.
 */
final class CloudflareR2Storage implements ObjectStorageInterface
{
    public function __construct(
        private readonly OtlpTracer $tracer,
    ) {}

    public function createPresignedUploadUrl(
        string $objectKey,
        string $contentType,
        int $expiresInSeconds = 300,
    ): array {
        return $this->tracer->traceChild(
            'r2.presign_upload',
            [
                'storage.system' => 'cloudflare-r2',
                'storage.object_key' => $objectKey,
                'storage.content_type' => $contentType,
            ],
            function () use ($objectKey, $contentType, $expiresInSeconds): array {
                $accountId = (string) (config('services.r2.account_id') ?: env('CLOUDFLARE_R2_ACCOUNT_ID', ''));
                $accessKey = (string) (config('services.r2.access_key_id') ?: env('CLOUDFLARE_R2_ACCESS_KEY_ID', ''));
                $secretKey = (string) (config('services.r2.secret_access_key') ?: env('CLOUDFLARE_R2_SECRET_ACCESS_KEY', ''));
                $bucket = (string) (config('services.r2.bucket') ?: env('CLOUDFLARE_R2_BUCKET_NAME', 'azurlane-assets'));
                $publicUrl = rtrim((string) (config('services.r2.public_url') ?: env('CLOUDFLARE_R2_PUBLIC_URL', 'https://cdn.azurlane.uk')), '/');

                if ($accountId === '' || $accessKey === '' || $secretKey === '') {
                    throw new RuntimeException('Cloudflare R2 credentials are not configured.');
                }

                $cleanKey = ltrim($objectKey, '/');
                $host = "{$accountId}.r2.cloudflarestorage.com";
                $region = 'auto';
                $service = 's3';
                $now = gmdate('Ymd\THis\Z');
                $dateStamp = gmdate('Ymd');
                $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";

                $encodedKey = implode('/', array_map('rawurlencode', explode('/', $cleanKey)));
                $canonicalUri = "/{$bucket}/{$encodedKey}";

                $queryParams = [
                    'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
                    'X-Amz-Credential' => "{$accessKey}/{$credentialScope}",
                    'X-Amz-Date' => $now,
                    'X-Amz-Expires' => (string) $expiresInSeconds,
                    'X-Amz-SignedHeaders' => 'content-type;host',
                ];
                ksort($queryParams);
                $canonicalQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

                $canonicalHeaders = "content-type:{$contentType}\nhost:{$host}\n";
                $signedHeaders = 'content-type;host';

                $canonicalRequest = implode("\n", [
                    'PUT',
                    $canonicalUri,
                    $canonicalQuery,
                    $canonicalHeaders,
                    $signedHeaders,
                    'UNSIGNED-PAYLOAD',
                ]);

                $stringToSign = implode("\n", [
                    'AWS4-HMAC-SHA256',
                    $now,
                    $credentialScope,
                    hash('sha256', $canonicalRequest),
                ]);

                $kDate = hash_hmac('sha256', $dateStamp, "AWS4{$secretKey}", true);
                $kRegion = hash_hmac('sha256', $region, $kDate, true);
                $kService = hash_hmac('sha256', $service, $kRegion, true);
                $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
                $signature = hash_hmac('sha256', $stringToSign, $kSigning);

                $uploadUrl = "https://{$host}{$canonicalUri}?{$canonicalQuery}&X-Amz-Signature={$signature}";

                return [
                    'upload_url' => $uploadUrl,
                    'public_url' => "{$publicUrl}/{$cleanKey}",
                    'object_key' => $cleanKey,
                    'method' => 'PUT',
                    'expires_in' => $expiresInSeconds,
                    'required_headers' => [
                        'Content-Type' => $contentType,
                    ],
                ];
            },
        );
    }
}
