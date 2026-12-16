<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\ChatHotPath\Models\ChatMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class ChatHotPathTest extends TestCase
{
    use RefreshDatabase;

    public function test_healthz_matches_openapi_contract(): void
    {
        $response = $this->getJson('/healthz');

        $response
            ->assertOk()
            ->assertJsonStructure(['status', 'service', 'engine', 'timestamp'])
            ->assertJson([
                'status' => 'ok',
                'service' => 'chat-hotpath',
                'engine' => 'laravel-swoole',
            ]);
    }

    public function test_list_messages_uses_hot_cache_and_cursor_pagination(): void
    {
        $baseTime = Carbon::parse('2026-12-16T03:00:00Z');

        foreach (['001', '002', '003', '004', '005'] as $idx => $suffix) {
            ChatMessage::query()->create([
                'id' => "01JFMESSAGE000000000000{$suffix}",
                'room_id' => 'room-general',
                'sender_type' => $suffix === '005' ? 'narrator' : 'npc',
                'sender_id' => $suffix === '005' ? 'narrator' : 'npc-innkeeper',
                'sender_name' => $suffix === '005' ? '場景旁白' : '老闆娘・艾琳',
                'content' => "Message {$suffix}",
                'attachment_url' => $suffix === '005' ? 'https://r2.azurlane.uk/img.png' : null,
                'scene_snapshot' => ['location' => '港邊酒館', 'weather' => '微風轉涼'],
                'created_at' => $baseTime->copy()->addSeconds($idx),
            ]);
        }

        // First hot-path request: cache miss -> reads DB & populates cache
        $firstPage = $this->getJson('/v1/rooms/room-general/messages?limit=2');

        $firstPage
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', '01JFMESSAGE000000000000005')
            ->assertJsonPath('data.0.attachment_url', 'https://r2.azurlane.uk/img.png')
            ->assertJsonPath('data.1.id', '01JFMESSAGE000000000000004')
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('meta.engine', 'laravel-swoole')
            ->assertJsonPath('meta.next_cursor', '01JFMESSAGE000000000000004');

        // Second identical hot-path request: cache hit
        $cachedPage = $this->getJson('/v1/rooms/room-general/messages?limit=2');
        $cachedPage
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', true)
            ->assertJsonPath('data.0.id', '01JFMESSAGE000000000000005');

        // Next page via cursor pagination (strictly older than 004, never uses OFFSET)
        $cursor = $firstPage->json('meta.next_cursor');
        $secondPage = $this->getJson("/v1/rooms/room-general/messages?limit=2&before_id={$cursor}");

        $secondPage
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', '01JFMESSAGE000000000000003')
            ->assertJsonPath('data.1.id', '01JFMESSAGE000000000000002')
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('meta.next_cursor', '01JFMESSAGE000000000000002');

        // Final page
        $lastCursor = $secondPage->json('meta.next_cursor');
        $lastPage = $this->getJson("/v1/rooms/room-general/messages?limit=2&before_id={$lastCursor}");

        $lastPage
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', '01JFMESSAGE000000000000001')
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.next_cursor', null);
    }

    public function test_list_messages_validates_limit_bounds(): void
    {
        $this->getJson('/v1/rooms/room-general/messages?limit=0')->assertStatus(422);
        $this->getJson('/v1/rooms/room-general/messages?limit=101')->assertStatus(422);
    }
}
