<?php

declare(strict_types=1);

namespace App\Modules\MediaStorage\Http\Controllers;

use App\Modules\MediaStorage\Contracts\ObjectStorageInterface;
use App\Modules\PlayerIdentity\Support\UserContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class UploadController
{
    private const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    public function __construct(
        private readonly ObjectStorageInterface $storage,
        private readonly UserContextResolver $userResolver,
    ) {}

    public function presign(Request $request): JsonResponse
    {
        if ($this->userResolver->resolve($request) === null) {
            return response()->json([
                'message' => 'Authentication required.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $validated = $request->validate([
            'folder' => ['required', 'string', 'in:npcs,scenes,attachments'],
            'content_type' => ['required', 'string', 'in:image/jpeg,image/png,image/webp,image/gif'],
            'filename' => ['nullable', 'string', 'max:120'],
        ]);

        $folder = (string) $validated['folder'];
        $contentType = (string) $validated['content_type'];
        $ext = self::MIME_TO_EXT[$contentType];
        $ulid = strtolower((string) Str::ulid());

        $objectKey = "{$folder}/{$ulid}.{$ext}";

        return response()->json(
            $this->storage->createPresignedUploadUrl($objectKey, $contentType, 300),
        );
    }
}
