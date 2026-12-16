<?php

declare(strict_types=1);

namespace App\Modules\MediaStorage\Contracts;

interface ObjectStorageInterface
{
    /**
     * Generate a short-lived S3-compatible Presigned PUT URL for direct browser upload.
     *
     * @return array{upload_url: string, public_url: string, object_key: string, method: string, expires_in: int, required_headers: array<string, string>}
     */
    public function createPresignedUploadUrl(
        string $objectKey,
        string $contentType,
        int $expiresInSeconds = 300,
    ): array;
}
