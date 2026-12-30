<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class R2PresignTest extends TestCase
{
    public function test_presign_requires_authentication(): void
    {
        $this->postJson('/v1/uploads/presign', [
            'folder' => 'npcs',
            'content_type' => 'image/jpeg',
            'filename' => 'mage.jpg',
        ])->assertStatus(401);
    }

    public function test_presign_generates_sigv4_r2_upload_url_and_cdn_public_url(): void
    {
        config()->set('services.r2', [
            'account_id' => 'testaccount123',
            'access_key_id' => 'testaccesskey',
            'secret_access_key' => 'testsecretkey',
            'bucket' => 'azurlane-assets',
            'public_url' => 'https://cdn.azurlane.uk',
        ]);

        $response = $this->withHeaders(['X-User-Sub' => 'presign-user-1'])
            ->postJson('/v1/uploads/presign', [
                'folder' => 'npcs',
                'content_type' => 'image/jpeg',
                'filename' => 'mage.jpg',
            ]);

        $response
            ->assertOk()
            ->assertJsonStructure([
                'upload_url',
                'public_url',
                'object_key',
                'method',
                'expires_in',
                'required_headers' => ['Content-Type'],
            ])
            ->assertJsonPath('method', 'PUT')
            ->assertJsonPath('expires_in', 300)
            ->assertJsonPath('required_headers.Content-Type', 'image/jpeg');

        $uploadUrl = (string) $response->json('upload_url');
        $publicUrl = (string) $response->json('public_url');
        $objectKey = (string) $response->json('object_key');

        $this->assertStringStartsWith('https://testaccount123.r2.cloudflarestorage.com/azurlane-assets/npcs/', $uploadUrl);
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $uploadUrl);
        $this->assertStringContainsString('X-Amz-Signature=', $uploadUrl);
        $this->assertSame("https://cdn.azurlane.uk/{$objectKey}", $publicUrl);
        $this->assertStringEndsWith('.jpg', $objectKey);
    }

    public function test_presign_rejects_disallowed_mime_type_and_folder(): void
    {
        $headers = ['X-User-Sub' => 'presign-user-1'];

        $this->withHeaders($headers)->postJson('/v1/uploads/presign', [
            'folder' => 'npcs',
            'content_type' => 'application/x-executable',
        ])->assertStatus(422);

        $this->withHeaders($headers)->postJson('/v1/uploads/presign', [
            'folder' => '../etc',
            'content_type' => 'image/png',
        ])->assertStatus(422);
    }
}
