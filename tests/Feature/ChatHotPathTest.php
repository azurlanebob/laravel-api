<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\ChatHotPath\Models\ChatMessage;
use App\Modules\ChatHotPath\Models\ChatMessageTranslation;
use App\Modules\ChatHotPath\Models\ActorAvatar;
use App\Modules\ChatHotPath\Support\SupportedLocales;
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
            ->assertJsonStructure(['status', 'service', 'engine', 'version', 'timestamp'])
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

    public function test_multilingual_resolution_prioritizes_own_original_then_cached_translation_then_pending(): void
    {
        $baseTime = Carbon::parse('2026-12-17T03:00:00Z');

        // 1. Japanese player message stored with Canonical English + ja original
        ChatMessage::query()->create([
            'id' => '01JFMULTI0000000000000001',
            'room_id' => 'tavern-1',
            'sender_type' => 'user',
            'sender_id' => 'player-ja',
            'sender_name' => '無名旅人',
            'source_locale' => 'ja',
            'content' => 'Good evening, innkeeper!',
            'original_content' => 'こんばんは、女将さん！',
            'created_at' => $baseTime,
        ]);

        // 2. NPC message authored in Canonical English
        ChatMessage::query()->create([
            'id' => '01JFMULTI0000000000000002',
            'room_id' => 'tavern-1',
            'sender_type' => 'npc',
            'sender_id' => 'npc-innkeeper',
            'sender_name' => '老闆娘・艾琳',
            'source_locale' => 'en',
            'content' => 'Welcome to the harbor tavern.',
            'original_content' => null,
            'created_at' => $baseTime->copy()->addSeconds(5),
        ]);

        ChatMessageTranslation::query()->create([
            'message_id' => '01JFMULTI0000000000000001',
            'locale' => 'zh-TW',
            'translated_content' => '晚安，老闆娘！',
            'created_at' => $baseTime,
        ]);
        ChatMessageTranslation::query()->create([
            'message_id' => '01JFMULTI0000000000000002',
            'locale' => 'zh-TW',
            'translated_content' => '歡迎來到港邊酒館。',
            'created_at' => $baseTime->copy()->addSeconds(5),
        ]);

        // Viewer in ja gets original Japanese for ja message, and pending English for untranslated NPC message
        $jaRes = $this->getJson('/v1/rooms/tavern-1/messages?locale=ja');
        $jaRes
            ->assertOk()
            ->assertJsonPath('data.0.id', '01JFMULTI0000000000000002')
            ->assertJsonPath('data.0.content', 'Welcome to the harbor tavern.')
            ->assertJsonPath('data.0.translation_pending', true)
            ->assertJsonPath('data.1.id', '01JFMULTI0000000000000001')
            ->assertJsonPath('data.1.content', 'こんばんは、女将さん！')
            ->assertJsonPath('data.1.canonical_content', 'Good evening, innkeeper!')
            ->assertJsonPath('data.1.is_translated', false)
            ->assertJsonPath('data.1.translation_pending', false);

        // Viewer in zh-TW (via zh-Hant-HK normalization) gets persisted zh-TW translations & separate cache key
        $twRes = $this->getJson('/v1/rooms/tavern-1/messages?locale=zh-Hant-HK');
        $twRes
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.content', '歡迎來到港邊酒館。')
            ->assertJsonPath('data.0.canonical_content', 'Welcome to the harbor tavern.')
            ->assertJsonPath('data.0.is_translated', true)
            ->assertJsonPath('data.0.translation_pending', false)
            ->assertJsonPath('data.1.content', '晚安，老闆娘！')
            ->assertJsonPath('data.1.original_content', 'こんばんは、女将さん！')
            ->assertJsonPath('data.1.is_translated', true);

        // Viewer in en gets Canonical English without pending flags
        $enRes = $this->getJson('/v1/rooms/tavern-1/messages?locale=en');
        $enRes
            ->assertOk()
            ->assertJsonPath('data.0.content', 'Welcome to the harbor tavern.')
            ->assertJsonPath('data.0.is_translated', false)
            ->assertJsonPath('data.1.content', 'Good evening, innkeeper!')
            ->assertJsonPath('data.1.is_translated', true);
    }

    public function test_legacy_non_english_messages_mark_pending_for_en_and_skip_cache_until_translated(): void
    {
        $baseTime = Carbon::parse('2026-12-17T03:00:00Z');
        ChatMessage::query()->create([
            'id' => '01JFLEGACY000000000000001',
            'room_id' => 'tavern-legacy',
            'sender_type' => 'npc',
            'sender_id' => 'npc-innkeeper',
            'sender_name' => '老闆娘・艾琳',
            'source_locale' => 'en',
            'content' => '歡迎來到港邊酒館！',
            'original_content' => null,
            'created_at' => $baseTime,
        ]);

        // Before translation exists: translation_pending=true, and NOT cached so next poll sees backfill
        $this->getJson('/v1/rooms/tavern-legacy/messages?locale=en')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.translation_pending', true)
            ->assertJsonPath('data.0.original_content', '歡迎來到港邊酒館！');

        ChatMessageTranslation::query()->create([
            'message_id' => '01JFLEGACY000000000000001',
            'locale' => 'en',
            'translated_content' => 'Welcome to the harbor tavern!',
            'created_at' => $baseTime,
        ]);

        $this->getJson('/v1/rooms/tavern-legacy/messages?locale=en')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.content', 'Welcome to the harbor tavern!')
            ->assertJsonPath('data.0.is_translated', true)
            ->assertJsonPath('data.0.translation_pending', false);
    }

    public function test_supported_locales_normalizes_all_eleven_canonical_tags(): void
    {
        $this->assertCount(11, SupportedLocales::ALL);
        $this->assertSame('zh-TW', SupportedLocales::normalize('zh-Hant-TW'));
        $this->assertSame('zh-TW', SupportedLocales::normalize('zh_HK'));
        $this->assertSame('zh-CN', SupportedLocales::normalize('zh'));
        $this->assertSame('pt-BR', SupportedLocales::normalize('pt-PT'));
        $this->assertSame('id', SupportedLocales::normalize('in-ID'));
        $this->assertSame('en', SupportedLocales::normalize('ar-SA'));
    }

    public function test_npc_avatar_timeline_enforces_star_timestamp_causality_on_messages_and_endpoint(): void
    {
        $baseTime = Carbon::parse('2026-12-17T05:00:00Z');
        $t1 = 570241110; // Star Year 1100-01-01 18:30
        $t2 = 570242550; // Next day (T2)

        ActorAvatar::query()->create([
            'id' => '01JFAVTIMELINE000000000001',
            'actor_type' => ActorAvatar::ACTOR_TYPE_NPC,
            'actor_id' => 'npc-knight',
            'effective_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 30],
            'effective_star_timestamp' => $t1,
            'image_url' => 'https://cdn.azurlane.uk/npcs/npc-knight/t1_sword.png',
            'appearance_delta' => 'Holding rune longsword',
            'trigger_reason' => 'equipment_changed',
            'created_at' => $baseTime,
        ]);

        ActorAvatar::query()->create([
            'id' => '01JFAVTIMELINE000000000002',
            'actor_type' => ActorAvatar::ACTOR_TYPE_NPC,
            'actor_id' => 'npc-knight',
            'effective_star_time' => ['year' => 1100, 'month' => 1, 'day' => 2, 'hour' => 18, 'minute' => 30],
            'effective_star_timestamp' => $t2,
            'image_url' => 'https://cdn.azurlane.uk/npcs/npc-knight/t2_shield.png',
            'appearance_delta' => 'Carrying iron shield',
            'trigger_reason' => 'equipment_changed',
            'created_at' => $baseTime->copy()->addMinutes(5),
        ]);

        ChatMessage::query()->create([
            'id' => '01JFCAV0000000000000000001',
            'room_id' => 'tavern-timeline',
            'sender_type' => 'npc',
            'sender_id' => 'npc-knight',
            'sender_name' => '流浪劍士・雷恩',
            'source_locale' => 'en',
            'content' => 'My sword is ready.',
            'star_timestamp' => $t1,
            'created_at' => $baseTime,
        ]);

        ChatMessage::query()->create([
            'id' => '01JFCAV0000000000000000002',
            'room_id' => 'tavern-timeline',
            'sender_type' => 'npc',
            'sender_id' => 'npc-knight',
            'sender_name' => '流浪劍士・雷恩',
            'source_locale' => 'en',
            'content' => 'I switched to an iron shield today.',
            'star_timestamp' => $t2,
            'created_at' => $baseTime->copy()->addMinutes(5),
        ]);

        // Uncapped query resolves each historical message bubble at its own msg.star_timestamp
        $this->getJson('/v1/rooms/tavern-timeline/messages?locale=en')
            ->assertOk()
            ->assertJsonPath('data.0.star_timestamp', $t2)
            ->assertJsonPath('data.0.sender_avatar_url', 'https://cdn.azurlane.uk/npcs/npc-knight/t2_shield.png')
            ->assertJsonPath('data.1.star_timestamp', $t1)
            ->assertJsonPath('data.1.sender_avatar_url', 'https://cdn.azurlane.uk/npcs/npc-knight/t1_sword.png');

        // Viewer still at T1 never sees T2 future shield portrait
        $this->getJson("/v1/rooms/tavern-timeline/messages?locale=en&viewer_star_timestamp={$t1}")
            ->assertOk()
            ->assertJsonPath('data.0.sender_avatar_url', 'https://cdn.azurlane.uk/npcs/npc-knight/t1_sword.png')
            ->assertJsonPath('data.1.sender_avatar_url', 'https://cdn.azurlane.uk/npcs/npc-knight/t1_sword.png');

        // NPC avatars endpoint strictly filters effective_star_timestamp <= as_of_star_timestamp
        $this->getJson("/v1/npcs/npc-knight/avatars?as_of_star_timestamp={$t1}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.active_avatar_url', 'https://cdn.azurlane.uk/npcs/npc-knight/t1_sword.png');

        $this->getJson("/v1/npcs/npc-knight/avatars?as_of_star_timestamp={$t2}")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.active_avatar_url', 'https://cdn.azurlane.uk/npcs/npc-knight/t2_shield.png');

        // Unified character actor_avatars timeline causality on messages, /v1/actors/character/{id}/avatars, and GET /v1/characters
        $charRes = $this->withHeaders(['X-User-Sub' => 'player-avatar-owner'])
            ->postJson('/v1/characters', [
                'age' => 22,
                'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
                'time_period' => 'morning',
            ])
            ->assertCreated();
        $charId = (string) $charRes->json('data.id');

        ActorAvatar::query()->create([
            'id' => '01JFCHARAVATAR000000000001',
            'actor_type' => ActorAvatar::ACTOR_TYPE_CHARACTER,
            'actor_id' => $charId,
            'effective_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
            'effective_star_timestamp' => $t1 - 630,
            'image_url' => 'https://cdn.azurlane.uk/characters/char1/t1_cloak.png',
            'visual_prompt' => 'secret prompt should stay hidden',
            'appearance_delta' => 'Linen cloak',
            'trigger_reason' => 'initial_spawn',
            'created_at' => $baseTime,
        ]);

        ActorAvatar::query()->create([
            'id' => '01JFCHARAVATAR000000000002',
            'actor_type' => ActorAvatar::ACTOR_TYPE_CHARACTER,
            'actor_id' => $charId,
            'effective_star_time' => ['year' => 1100, 'month' => 1, 'day' => 2, 'hour' => 18, 'minute' => 30],
            'effective_star_timestamp' => $t2,
            'image_url' => 'https://cdn.azurlane.uk/characters/char1/t2_armor.png',
            'visual_prompt' => 'secret future prompt',
            'appearance_delta' => 'Steel breastplate',
            'trigger_reason' => 'equipment_changed',
            'created_at' => $baseTime->copy()->addMinutes(10),
        ]);

        ChatMessage::query()->create([
            'id' => '01JFCAVCHAR000000000000001',
            'room_id' => 'tavern-char-timeline',
            'sender_type' => 'user',
            'sender_id' => 'player-avatar-owner',
            'sender_name' => '無名旅人',
            'character_id' => $charId,
            'source_locale' => 'en',
            'content' => 'In my cloak.',
            'star_timestamp' => $t1,
            'created_at' => $baseTime,
        ]);

        ChatMessage::query()->create([
            'id' => '01JFCAVCHAR000000000000002',
            'room_id' => 'tavern-char-timeline',
            'sender_type' => 'user',
            'sender_id' => 'player-avatar-owner',
            'sender_name' => '無名旅人',
            'character_id' => $charId,
            'source_locale' => 'en',
            'content' => 'Now wearing steel armor.',
            'star_timestamp' => $t2,
            'created_at' => $baseTime->copy()->addMinutes(10),
        ]);

        // Uncapped viewer sees each message's own historical portrait
        $this->getJson('/v1/rooms/tavern-char-timeline/messages?locale=en')
            ->assertOk()
            ->assertJsonPath('data.0.sender_avatar_url', 'https://cdn.azurlane.uk/characters/char1/t2_armor.png')
            ->assertJsonPath('data.1.sender_avatar_url', 'https://cdn.azurlane.uk/characters/char1/t1_cloak.png');

        // Viewer capped at T1 never sees T2 armor portrait
        $this->getJson("/v1/rooms/tavern-char-timeline/messages?locale=en&viewer_star_timestamp={$t1}")
            ->assertOk()
            ->assertJsonPath('data.0.sender_avatar_url', 'https://cdn.azurlane.uk/characters/char1/t1_cloak.png')
            ->assertJsonPath('data.1.sender_avatar_url', 'https://cdn.azurlane.uk/characters/char1/t1_cloak.png');

        // Unified /v1/actors/character/{id}/avatars enforces <= as_of_star_timestamp & strips visual_prompt
        $actorRes = $this->getJson("/v1/actors/character/{$charId}/avatars?as_of_star_timestamp={$t1}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.actor_type', 'character')
            ->assertJsonPath('meta.active_avatar_url', 'https://cdn.azurlane.uk/characters/char1/t1_cloak.png');
        $this->assertStringNotContainsString('secret prompt should stay hidden', json_encode($actorRes->json()));

        // GET /v1/characters enriches character with <= current_star_timestamp avatar_url & avatars
        $listRes = $this->withHeaders(['X-User-Sub' => 'player-avatar-owner'])
            ->getJson('/v1/characters')
            ->assertOk()
            ->assertJsonPath('data.0.avatar_url', 'https://cdn.azurlane.uk/characters/char1/t1_cloak.png')
            ->assertJsonCount(1, 'data.0.avatars');
        $this->assertStringNotContainsString('secret prompt', json_encode($listRes->json()));
    }

    public function test_list_messages_isolates_character_id_with_cache_and_causality_and_default_limit_50(): void
    {
        $baseTime = Carbon::parse('2026-12-22T03:00:00Z');
        $t1 = 570240480;
        $t2 = 570249999;

        for ($i = 1; $i <= 55; $i++) {
            $suffix = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            ChatMessage::query()->create([
                'id' => "01JFCHARA0000000000000{$suffix}",
                'room_id' => 'tavern-1',
                'sender_type' => 'user',
                'sender_id' => 'player-1',
                'sender_name' => '無名旅人',
                'character_id' => 'char-A',
                'source_locale' => 'en',
                'content' => "Char A message {$i}",
                'star_timestamp' => $t1,
                'created_at' => $baseTime->copy()->addSeconds($i),
            ]);
        }

        ChatMessage::query()->create([
            'id' => '01JFCHARB0000000000000999',
            'room_id' => 'tavern-1',
            'sender_type' => 'user',
            'sender_id' => 'player-1',
            'sender_name' => '無名旅人',
            'character_id' => 'char-B',
            'source_locale' => 'en',
            'content' => 'Char B future message',
            'star_timestamp' => $t2,
            'created_at' => $baseTime->copy()->addMinutes(5),
        ]);

        // Default limit is 50 and isolates char-A
        $resA = $this->getJson('/v1/rooms/tavern-1/messages?character_id=char-A&locale=en');
        $resA
            ->assertOk()
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.character_id', 'char-A');

        // Second call hits char-A cache
        $this->getJson('/v1/rooms/tavern-1/messages?character_id=char-A&locale=en')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', true);

        // char-B uses isolated cache key & data
        $this->getJson('/v1/rooms/tavern-1/messages?character_id=char-B&locale=en')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.character_id', 'char-B');

        // Causality filter: char-B at t2 is hidden when viewer_star_timestamp = t1
        $this->getJson("/v1/rooms/tavern-1/messages?character_id=char-B&locale=en&viewer_star_timestamp={$t1}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_bob50_native_non_english_messages_resolve_immediately_and_backfill_english(): void
    {
        $baseTime = Carbon::parse('2026-12-27T02:00:00Z');
        ChatMessage::query()->create([
            'id' => '01JFBOB50NATIVE0000000001',
            'room_id' => 'tavern-bob50',
            'sender_type' => 'npc',
            'sender_id' => 'npc-innkeeper',
            'sender_name' => '老闆娘・艾琳',
            'source_locale' => 'zh-TW',
            'content' => '',
            'original_content' => '夜晚的海風涼了些，先喝碗熱湯吧。',
            'created_at' => $baseTime,
        ]);

        // Same-locale viewer (zh-TW) gets native original immediately with zero translation delay
        $this->getJson('/v1/rooms/tavern-bob50/messages?locale=zh-TW')
            ->assertOk()
            ->assertJsonPath('data.0.content', '夜晚的海風涼了些，先喝碗熱湯吧。')
            ->assertJsonPath('data.0.original_content', '夜晚的海風涼了些，先喝碗熱湯吧。')
            ->assertJsonPath('data.0.source_locale', 'zh-TW')
            ->assertJsonPath('data.0.is_translated', false)
            ->assertJsonPath('data.0.translation_pending', false);

        // English viewer before async English backfill gets translation_pending=true and skips hot cache
        $this->getJson('/v1/rooms/tavern-bob50/messages?locale=en')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.content', '夜晚的海風涼了些，先喝碗熱湯吧。')
            ->assertJsonPath('data.0.is_translated', false)
            ->assertJsonPath('data.0.translation_pending', true);

        // Japanese viewer before backfill also sees translation_pending=true
        $this->getJson('/v1/rooms/tavern-bob50/messages?locale=ja')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.translation_pending', true);

        // Once async English baseline translation lands in chat_message_translations, en viewer resolves it
        ChatMessageTranslation::query()->create([
            'message_id' => '01JFBOB50NATIVE0000000001',
            'locale' => 'en',
            'translated_content' => 'The night sea breeze has grown chilly—have a bowl of hot soup first.',
            'created_at' => $baseTime->copy()->addSeconds(2),
        ]);

        $this->getJson('/v1/rooms/tavern-bob50/messages?locale=en')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.content', 'The night sea breeze has grown chilly—have a bowl of hot soup first.')
            ->assertJsonPath('data.0.canonical_content', 'The night sea breeze has grown chilly—have a bowl of hot soup first.')
            ->assertJsonPath('data.0.original_content', '夜晚的海風涼了些，先喝碗熱湯吧。')
            ->assertJsonPath('data.0.is_translated', true)
            ->assertJsonPath('data.0.translation_pending', false);
    }

    public function test_list_messages_preserves_entry_type_and_beat_type_for_action_messages(): void
    {
        $baseTime = Carbon::parse('2027-01-02T07:00:00Z');

        ChatMessage::query()->create([
            'id' => '01JFBOB60ACTION0000000001',
            'room_id' => 'tavern-bob60',
            'sender_type' => 'npc',
            'entry_type' => 'action',
            'sender_id' => 'npc-fishmonger',
            'sender_name' => '港邊市集的女子',
            'character_id' => 'char-bob60',
            'source_locale' => 'zh-TW',
            'content' => 'Places a silver cod gently onto the wooden board.',
            'original_content' => '將一尾銀鱈魚輕輕放在木板上。',
            'scene_snapshot' => [
                'location' => '港邊市集',
                'weather' => '晴朗微風',
                'beat_type' => 'action_only',
            ],
            'created_at' => $baseTime,
        ]);

        ChatMessage::query()->create([
            'id' => '01JFBOB60ACTION0000000002',
            'room_id' => 'tavern-bob60',
            'sender_type' => 'npc',
            'entry_type' => 'dialogue',
            'sender_id' => 'npc-fishmonger',
            'sender_name' => '港邊市集的女子',
            'character_id' => 'char-bob60',
            'source_locale' => 'zh-TW',
            'content' => 'How many would you like?',
            'original_content' => '這條魚還算新鮮，你想要幾條？',
            'scene_snapshot' => [
                'location' => '港邊市集',
                'weather' => '晴朗微風',
                'beat_type' => 'dialogue',
            ],
            'created_at' => $baseTime->copy()->addSeconds(1),
        ]);

        $this->getJson('/v1/rooms/tavern-bob60/messages?character_id=char-bob60&locale=zh-TW')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', false)
            ->assertJsonPath('data.0.id', '01JFBOB60ACTION0000000002')
            ->assertJsonPath('data.0.entry_type', 'dialogue')
            ->assertJsonPath('data.0.beat_type', 'dialogue')
            ->assertJsonPath('data.1.id', '01JFBOB60ACTION0000000001')
            ->assertJsonPath('data.1.entry_type', 'action')
            ->assertJsonPath('data.1.beat_type', 'action_only');

        // Cached hot-path read must also retain entry_type & beat_type
        $this->getJson('/v1/rooms/tavern-bob60/messages?character_id=char-bob60&locale=zh-TW')
            ->assertOk()
            ->assertJsonPath('meta.cache_hit', true)
            ->assertJsonPath('data.1.entry_type', 'action')
            ->assertJsonPath('data.1.beat_type', 'action_only');
    }
}
