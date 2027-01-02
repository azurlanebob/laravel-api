<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class StorybookTest extends TestCase
{
    use RefreshDatabase;

    public function test_storybook_schema_and_npc_lifespan_backfill(): void
    {
        $this->assertTrue(Schema::hasColumns('chat_messages', ['chapter_id', 'entry_type']));
        $this->assertTrue(Schema::hasColumns('chapters', [
            'id',
            'world_id',
            'room_id',
            'character_id',
            'location_id',
            'location_name',
            'title_canonical',
            'title_custom',
            'title_translations',
            'title_status',
            'start_star_timestamp',
            'end_star_timestamp',
        ]));
        $this->assertTrue(Schema::hasColumns('story_participants', [
            'message_id',
            'entity_type',
            'entity_id',
            'world_id',
            'participant_role',
            'star_timestamp',
        ]));
        $this->assertTrue(Schema::hasColumns('npcs', [
            'age_at_spawn',
            'birth_star_timestamp',
            'natural_lifespan_years',
            'expected_death_star_timestamp',
            'death_star_timestamp',
        ]));

        $world = DB::table('worlds')->where('id', 'world_medieval')->first();
        $this->assertNotNull($world);
        $races = json_decode((string) $world->races, true);
        $this->assertIsArray($races);
        $byKey = [];
        foreach ($races as $r) {
            $byKey[$r['key']] = $r;
        }
        $this->assertSame(100, $byKey['human']['natural_lifespan_years']);
        $this->assertSame(75, $byKey['orc']['natural_lifespan_years']);
        $this->assertSame(120, $byKey['dragonborn']['natural_lifespan_years']);
        $this->assertSame(180, $byKey['half_elf']['natural_lifespan_years']);
        $this->assertSame(240, $byKey['star_cantor_kin']['natural_lifespan_years']);
        $this->assertSame(350, $byKey['dwarf']['natural_lifespan_years']);
        $this->assertSame(700, $byKey['elf']['natural_lifespan_years']);

        $innkeeper = DB::table('npcs')->where('id', 'npc-innkeeper')->first();
        $this->assertNotNull($innkeeper);
        $this->assertSame(34, (int) $innkeeper->age_at_spawn);
        $this->assertSame(100, (int) $innkeeper->natural_lifespan_years);
        $this->assertNotNull($innkeeper->birth_star_timestamp);
        $this->assertNotNull($innkeeper->expected_death_star_timestamp);
        $this->assertGreaterThan((int) $innkeeper->birth_star_timestamp, (int) $innkeeper->expected_death_star_timestamp);
    }

    public function test_public_guest_can_browse_directory_and_read_chronological_storybook_with_strict_secret_isolation(): void
    {
        $now = now('UTC');
        $charId = '01JFCHAR000000000000000001';
        $ts1050 = StarCalendar::toTimestamp(['year' => 1050, 'month' => 2, 'day' => 5, 'hour' => 10, 'minute' => 0]);
        $ts1100 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 30]);

        DB::table('player_characters')->insert([
            'id' => $charId,
            'user_sub' => 'google-sub-secret-owner-999',
            'world_id' => 'world_medieval',
            'name' => '亞瑟・晨星',
            'is_active' => true,
            'appearance_template' => 'travel_worn',
            'visibility_profile' => json_encode([
                'race' => '人類',
                'gender' => '男性',
                'body_type' => '勻稱',
                'appearance_notes' => '披著風塵旅袍的劍客',
                'visible_equipment' => [],
            ], JSON_UNESCAPED_UNICODE),
            'identity_card' => json_encode([
                'names' => [['value' => '亞瑟・晨星', 'status' => 'confirmed']],
                'origins' => [['value' => '流亡騎士', 'status' => 'confirmed']],
                'titles' => [],
                'skills' => [['value' => '星界禁術', 'status' => 'confirmed']],
                'passives' => [],
                'items' => [],
                'backstory' => 'Secret hidden backstory',
            ], JSON_UNESCAPED_UNICODE),
            'starting_star_time' => json_encode(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]),
            'current_star_time' => json_encode(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 30]),
            'current_star_timestamp' => $ts1100,
            'birth_star_year' => 1075,
            'birth_star_timestamp' => $ts1100 - (25 * StarCalendar::MINUTES_PER_YEAR),
            'age' => 25,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Add chapter and unchaptered message + cross-era NPC timeline
        $chapId = '01JFCHAP000000000000000001';
        DB::table('chapters')->insert([
            'id' => $chapId,
            'world_id' => 'world_medieval',
            'room_id' => 'tavern-1',
            'character_id' => $charId,
            'location_id' => 'loc-harbor-tavern',
            'location_name' => '港邊酒館',
            'title_canonical' => 'Rainy Night at the Harbor Tavern',
            'title_translations' => json_encode([
                'en' => 'Rainy Night at the Harbor Tavern',
                'zh-TW' => '港邊酒館的雨夜',
            ], JSON_UNESCAPED_UNICODE),
            'title_status' => 'generated',
            'start_star_timestamp' => $ts1100,
            'end_star_timestamp' => $ts1100 + 15,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Notice message ID order is intentionally opposite to star_timestamp to verify chronological ordering!
        $msgLaterId = '01JFMSG0000000000000000001'; // created earlier in wall clock, later in Star Calendar (1100)
        $msgOlderId = '01JFMSG0000000000000000002'; // created later in wall clock, earlier in Star Calendar (1050, unchaptered)
        $msgThirdId = '01JFMSG0000000000000000003';

        DB::table('chat_messages')->insert([
            [
                'id' => $msgLaterId,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'chapter_id' => $chapId,
                'sender_type' => 'user',
                'entry_type' => 'dialogue',
                'sender_id' => 'google-sub-secret-owner-999',
                'sender_name' => '無名旅人',
                'character_id' => $charId,
                'source_locale' => 'zh-TW',
                'content' => 'I need a warm bowl of soup.',
                'original_content' => '請給我一碗熱湯。',
                'scene_snapshot' => json_encode(['location' => '港邊酒館', 'star_timestamp' => $ts1100], JSON_UNESCAPED_UNICODE),
                'star_timestamp' => $ts1100,
                'created_at' => $now,
            ],
            [
                'id' => $msgOlderId,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'chapter_id' => null,
                'sender_type' => 'npc',
                'entry_type' => 'dialogue',
                'sender_id' => 'npc-innkeeper',
                'sender_name' => '老闆娘・艾琳',
                'character_id' => null,
                'source_locale' => 'en',
                'content' => 'Long ago, the harbor bells rang at dusk.',
                'original_content' => null,
                'scene_snapshot' => json_encode(['location' => '港邊酒館', 'star_timestamp' => $ts1050], JSON_UNESCAPED_UNICODE),
                'star_timestamp' => $ts1050,
                'created_at' => $now,
            ],
            [
                'id' => $msgThirdId,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'chapter_id' => $chapId,
                'sender_type' => 'narrator',
                'entry_type' => 'narration',
                'sender_id' => 'narrator',
                'sender_name' => '場景旁白',
                'character_id' => $charId,
                'source_locale' => 'en',
                'content' => 'Steam rose gently from the hearth.',
                'original_content' => null,
                'scene_snapshot' => json_encode(['location' => '港邊酒館', 'star_timestamp' => $ts1100 + 5], JSON_UNESCAPED_UNICODE),
                'star_timestamp' => $ts1100 + 5,
                'created_at' => $now,
            ],
        ]);

        DB::table('chat_message_translations')->insert([
            [
                'message_id' => $msgOlderId,
                'locale' => 'zh-TW',
                'translated_content' => '許久以前，黃昏的港邊曾響起鐘聲。',
                'created_at' => $now,
            ],
            [
                'message_id' => $msgThirdId,
                'locale' => 'zh-TW',
                'translated_content' => '壁爐上的熱氣緩緩升起。',
                'created_at' => $now,
            ],
        ]);

        DB::table('story_participants')->insert([
            [
                'message_id' => $msgOlderId,
                'entity_type' => 'npc',
                'entity_id' => 'npc-innkeeper',
                'world_id' => 'world_medieval',
                'participant_role' => 'speaker',
                'star_timestamp' => $ts1050,
                'created_at' => $now,
            ],
            [
                'message_id' => $msgLaterId,
                'entity_type' => 'character',
                'entity_id' => $charId,
                'world_id' => 'world_medieval',
                'participant_role' => 'speaker',
                'star_timestamp' => $ts1100,
                'created_at' => $now,
            ],
            [
                'message_id' => $msgLaterId,
                'entity_type' => 'npc',
                'entity_id' => 'npc-innkeeper',
                'world_id' => 'world_medieval',
                'participant_role' => 'present',
                'star_timestamp' => $ts1100,
                'created_at' => $now,
            ],
            [
                'message_id' => $msgThirdId,
                'entity_type' => 'character',
                'entity_id' => $charId,
                'world_id' => 'world_medieval',
                'participant_role' => 'present',
                'star_timestamp' => $ts1100 + 5,
                'created_at' => $now,
            ],
            [
                'message_id' => $msgThirdId,
                'entity_type' => 'npc',
                'entity_id' => 'npc-innkeeper',
                'world_id' => 'world_medieval',
                'participant_role' => 'present',
                'star_timestamp' => $ts1100 + 5,
                'created_at' => $now,
            ],
        ]);

        // 1. Public directory (no auth headers) shows real character name & NPCs, never leaks secrets
        $dirRes = $this->getJson('/v1/storybooks?world_id=world_medieval&locale=zh-TW');
        $dirRes->assertOk();
        $dirJson = json_encode($dirRes->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('亞瑟・晨星', $dirJson);
        $this->assertStringContainsString('老闆娘・艾琳', $dirJson);
        $this->assertStringNotContainsString('google-sub-secret-owner-999', $dirJson);
        $this->assertStringNotContainsString('星界禁術', $dirJson);
        $this->assertStringNotContainsString('persona_prompt', $dirJson);
        $this->assertStringNotContainsString('outward_demeanor', $dirJson);
        $this->assertStringNotContainsString('inner_motivation', $dirJson);
        $this->assertStringNotContainsString('rpg_class', $dirJson);
        $this->assertStringNotContainsString('birth_star_timestamp', $dirJson);

        // 2. Public NPC storybook sorts chronologically (1050 past_notes BEFORE 1100 chapter) & supports cursor pagination
        $npcPage1 = $this->getJson('/v1/storybooks/npc/npc-innkeeper?world_id=world_medieval&locale=zh-TW&limit=2');
        $npcPage1->assertOk();
        $npcData = $npcPage1->json('data');
        $this->assertSame('往昔手記', $npcData['chapters'][0]['title']);
        $this->assertTrue($npcData['chapters'][0]['is_virtual_past_notes']);
        $this->assertSame('港邊酒館的雨夜', $npcData['chapters'][1]['title']);
        $this->assertFalse($npcData['chapters'][1]['can_rename']);

        $entries1 = $npcData['entries'];
        $this->assertCount(2, $entries1);
        $this->assertSame($msgOlderId, $entries1[0]['id']);
        $this->assertSame('許久以前，黃昏的港邊曾響起鐘聲。', $entries1[0]['content']);
        $this->assertSame($msgLaterId, $entries1[1]['id']);
        // Observer view displays real character name instead of "無名旅人"
        $this->assertSame('亞瑟・晨星', $entries1[1]['sender_name']);
        $this->assertSame('請給我一碗熱湯。', $entries1[1]['content']);

        $cursor = $npcPage1->json('meta.next_cursor');
        $this->assertTrue($npcPage1->json('meta.has_more'));
        $this->assertNotNull($cursor);

        $npcPage2 = $this->getJson(sprintf(
            '/v1/storybooks/npc/npc-innkeeper?world_id=world_medieval&locale=zh-TW&limit=2&after_star_ts=%d&after_id=%s',
            $cursor['after_star_ts'],
            $cursor['after_id'],
        ));
        $npcPage2->assertOk();
        $this->assertFalse($npcPage2->json('meta.has_more'));
        $this->assertCount(1, $npcPage2->json('data.entries'));
        $this->assertSame($msgThirdId, $npcPage2->json('data.entries.0.id'));
        $this->assertSame('壁爐上的熱氣緩緩升起。', $npcPage2->json('data.entries.0.content'));

        $fullNpcJson = json_encode($npcPage1->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('internal_thought', $fullNpcJson);
        $this->assertStringNotContainsString('life_goal', $fullNpcJson);
        $this->assertStringNotContainsString('surface_persona', $fullNpcJson);
        $this->assertStringNotContainsString('outward_demeanor', $fullNpcJson);
        $this->assertStringNotContainsString('inner_motivation', $fullNpcJson);
        $this->assertStringNotContainsString('personality_profile', $fullNpcJson);
        $this->assertStringNotContainsString('visual_prompt', $fullNpcJson);
        $this->assertStringNotContainsString('google-sub-secret-owner-999', $fullNpcJson);
    }

    public function test_only_character_owner_can_rename_their_chapter(): void
    {
        $now = now('UTC');
        $charId = '01JFCHAR000000000000000002';
        $chapId = '01JFCHAP000000000000000002';
        $ts = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 12, 'minute' => 0]);

        DB::table('player_characters')->insert([
            'id' => $charId,
            'user_sub' => 'owner-sub-a',
            'world_id' => 'world_medieval',
            'name' => '莉亞',
            'is_active' => true,
            'appearance_template' => 'ordinary',
            'visibility_profile' => json_encode(['race' => '精靈'], JSON_UNESCAPED_UNICODE),
            'identity_card' => json_encode(['backstory' => ''], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('chapters')->insert([
            'id' => $chapId,
            'world_id' => 'world_medieval',
            'room_id' => 'tavern-1',
            'character_id' => $charId,
            'location_name' => '港邊酒館',
            'title_canonical' => 'First Cup at Dawn',
            'title_status' => 'generated',
            'start_star_timestamp' => $ts,
            'end_star_timestamp' => $ts,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. Guest -> 401
        $this->patchJson("/v1/storybooks/chapters/{$chapId}", ['title' => 'Guest Attempt'])
            ->assertStatus(401);

        // 2. Player B -> 403
        $this->withHeaders(['X-User-Sub' => 'other-player-b'])
            ->patchJson("/v1/storybooks/chapters/{$chapId}", ['title' => 'Player B Attempt'])
            ->assertStatus(403);

        // 3. Owner Player A -> 200 and updated custom title
        $ownerView = $this->withHeaders(['X-User-Sub' => 'owner-sub-a'])
            ->getJson("/v1/storybooks/character/{$charId}?world_id=world_medieval&locale=zh-TW");
        $ownerView->assertOk();
        $this->assertTrue($ownerView->json('data.profile.is_owner'));
        $this->assertTrue($ownerView->json('data.chapters.0.can_rename'));

        $renameRes = $this->withHeaders(['X-User-Sub' => 'owner-sub-a'])
            ->patchJson("/v1/storybooks/chapters/{$chapId}", [
                'title' => '黎明前的第一杯麥酒',
                'locale' => 'zh-TW',
            ]);
        $renameRes->assertOk();
        $this->assertSame('黎明前的第一杯麥酒', $renameRes->json('data.title'));
        $this->assertTrue($renameRes->json('data.is_custom_title'));

        // Reset back to default generated title
        $resetRes = $this->withHeaders(['X-User-Sub' => 'owner-sub-a'])
            ->patchJson("/v1/storybooks/chapters/{$chapId}", [
                'reset_to_default' => true,
                'locale' => 'en',
            ]);
        $resetRes->assertOk();
        $this->assertSame('First Cup at Dawn', $resetRes->json('data.title'));
        $this->assertFalse($resetRes->json('data.is_custom_title'));
    }

    public function test_character_storybook_projects_actor_avatars_and_chapter_covers(): void
    {
        $now = now('UTC');
        $charId = '01JFCHAR000000000000000099';
        $chap1Id = '01JFCHAP000000000000000098';
        $chap2Id = '01JFCHAP000000000000000099';
        $t1 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 9, 'minute' => 0]);
        $t2 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 3, 'hour' => 15, 'minute' => 0]);

        DB::table('player_characters')->insert([
            'id' => $charId,
            'user_sub' => 'owner-sub-storybook',
            'world_id' => 'world_medieval',
            'name' => '凱倫',
            'is_active' => true,
            'appearance_template' => 'ordinary',
            'visibility_profile' => json_encode(['race' => '人類'], JSON_UNESCAPED_UNICODE),
            'identity_card' => json_encode(['backstory' => ''], JSON_UNESCAPED_UNICODE),
            'current_star_timestamp' => $t2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('actor_avatars')->insert([
            [
                'id' => '01JFAVCHARSB00000000000001',
                'world_id' => 'world_medieval',
                'actor_type' => 'character',
                'actor_id' => $charId,
                'effective_star_time' => json_encode(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]),
                'effective_star_timestamp' => $t1 - 60,
                'image_url' => 'https://cdn.azurlane.uk/characters/kailun/t1.png',
                'visual_prompt' => 'secret prompt 1',
                'trigger_reason' => 'initial_spawn',
                'created_at' => $now,
            ],
            [
                'id' => '01JFAVCHARSB00000000000002',
                'world_id' => 'world_medieval',
                'actor_type' => 'character',
                'actor_id' => $charId,
                'effective_star_time' => json_encode(['year' => 1100, 'month' => 1, 'day' => 3, 'hour' => 15, 'minute' => 0]),
                'effective_star_timestamp' => $t2,
                'image_url' => 'https://cdn.azurlane.uk/characters/kailun/t2.png',
                'visual_prompt' => 'secret prompt 2',
                'trigger_reason' => 'equipment_changed',
                'created_at' => $now,
            ],
        ]);

        DB::table('chapters')->insert([
            [
                'id' => $chap1Id,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'character_id' => $charId,
                'location_name' => '港邊酒館',
                'title_canonical' => 'Chapter One',
                'title_status' => 'generated',
                'start_star_timestamp' => $t1,
                'end_star_timestamp' => $t1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $chap2Id,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'character_id' => $charId,
                'location_name' => '鐵匠鋪',
                'title_canonical' => 'Chapter Two',
                'title_status' => 'generated',
                'start_star_timestamp' => $t2,
                'end_star_timestamp' => $t2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $msg1 = '01JFSBCHARMSG0000000000001';
        $msg2 = '01JFSBCHARMSG0000000000002';
        DB::table('chat_messages')->insert([
            [
                'id' => $msg1,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'chapter_id' => $chap1Id,
                'sender_type' => 'user',
                'entry_type' => 'dialogue',
                'sender_id' => 'owner-sub-storybook',
                'sender_name' => '無名旅人',
                'character_id' => $charId,
                'source_locale' => 'en',
                'content' => 'First day at the tavern.',
                'star_timestamp' => $t1,
                'created_at' => $now,
            ],
            [
                'id' => $msg2,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'chapter_id' => $chap2Id,
                'sender_type' => 'user',
                'entry_type' => 'dialogue',
                'sender_id' => 'owner-sub-storybook',
                'sender_name' => '無名旅人',
                'character_id' => $charId,
                'source_locale' => 'en',
                'content' => 'Bought new gear at the forge.',
                'star_timestamp' => $t2,
                'created_at' => $now,
            ],
        ]);
        DB::table('story_participants')->insert([
            [
                'message_id' => $msg1,
                'entity_type' => 'character',
                'entity_id' => $charId,
                'world_id' => 'world_medieval',
                'participant_role' => 'speaker',
                'star_timestamp' => $t1,
                'created_at' => $now,
            ],
            [
                'message_id' => $msg2,
                'entity_type' => 'character',
                'entity_id' => $charId,
                'world_id' => 'world_medieval',
                'participant_role' => 'speaker',
                'star_timestamp' => $t2,
                'created_at' => $now,
            ],
        ]);

        $dirRes = $this->getJson('/v1/storybooks?world_id=world_medieval&entity_type=character&locale=zh-TW')
            ->assertOk();
        $this->assertSame('https://cdn.azurlane.uk/characters/kailun/t2.png', $dirRes->json('data.0.avatar_url'));

        $readerRes = $this->getJson("/v1/storybooks/character/{$charId}?world_id=world_medieval&locale=en")
            ->assertOk()
            ->assertJsonPath('data.profile.avatar_url', 'https://cdn.azurlane.uk/characters/kailun/t2.png')
            ->assertJsonCount(2, 'data.profile.avatars')
            ->assertJsonPath('data.chapters.0.avatar_url', 'https://cdn.azurlane.uk/characters/kailun/t1.png')
            ->assertJsonPath('data.chapters.1.avatar_url', 'https://cdn.azurlane.uk/characters/kailun/t2.png')
            ->assertJsonPath('data.entries.0.sender_avatar_url', 'https://cdn.azurlane.uk/characters/kailun/t1.png')
            ->assertJsonPath('data.entries.1.sender_avatar_url', 'https://cdn.azurlane.uk/characters/kailun/t2.png');

        $this->assertStringNotContainsString('secret prompt', json_encode($readerRes->json()));
    }

    public function test_storybook_projects_npc_identity_and_appearance_timelines_preserving_historical_names(): void
    {
        $now = now('UTC');
        $npcId = 'npc-dyn-anna-storybook';
        $charId = '01JSTORYCHARANNA000000001';

        DB::table('npcs')->insert([
            'id' => $npcId,
            'world_id' => 'world_medieval',
            'name' => '呼救女子',
            'canonical_name' => 'Woman Crying for Help',
            'translations' => json_encode(['en' => 'Woman Crying for Help', 'zh-TW' => '呼救女子']),
            'race' => '人類',
            'rpg_class' => '旅人',
            'persona_prompt' => '在迷霧森林呼救的女子。',
            'appearance_summary' => '年輕女性，膚色蒼白，全身赤裸，蜷縮在樹根旁。',
            'mobility' => 'transient',
            'home_location' => '迷霧森林',
            'is_dynamic' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $t1 = 57024000000 + 8 * 60;
        $t2 = 57024000000 + 9 * 60;

        DB::table('world_entity_states')->insert([
            [
                'id' => '01JSTATEDYNANNAID00000001',
                'world_id' => 'world_medieval',
                'entity_type' => 'npc_identity',
                'entity_id' => $npcId,
                'status' => 'named',
                'state_payload' => json_encode([
                    'name' => '安娜',
                    'canonical_name' => 'Anna',
                    'translations' => ['en' => 'Anna', 'zh-TW' => '安娜', 'ja' => 'アンナ'],
                    'aliases' => ['呼救女子', 'Woman Crying for Help'],
                    'witness_character_ids' => [$charId],
                ]),
                'summary_en' => 'Woman Crying for Help became known as Anna.',
                'summary_original' => '呼救女子被正式稱呼為「安娜」。',
                'source_locale' => 'zh-TW',
                'is_major_event' => false,
                'effective_star_timestamp' => $t2,
                'created_at' => $now,
            ],
            [
                'id' => '01JSTATEDYNANNAAPP0000001',
                'world_id' => 'world_medieval',
                'entity_type' => 'npc_appearance',
                'entity_id' => $npcId,
                'status' => 'appearance_updated',
                'state_payload' => json_encode([
                    'appearance_summary_en' => 'Young pale-skinned woman wearing borrowed leather armor and a wool cloak.',
                    'appearance_summary' => '年輕女性，膚色蒼白，已穿上借來的皮甲與斗篷。',
                    'translations' => [
                        'en' => 'Young pale-skinned woman wearing borrowed leather armor and a wool cloak.',
                        'zh-TW' => '年輕女性，膚色蒼白，已穿上借來的皮甲與斗篷。',
                    ],
                ]),
                'summary_en' => 'Young pale-skinned woman wearing borrowed leather armor and a wool cloak.',
                'summary_original' => '年輕女性，膚色蒼白，已穿上借來的皮甲與斗篷。',
                'source_locale' => 'zh-TW',
                'is_major_event' => false,
                'effective_star_timestamp' => $t2,
                'created_at' => $now,
            ],
        ]);

        $msg1 = '01JSTORYANNAMSG0000000001';
        $msg2 = '01JSTORYANNAMSG0000000002';
        DB::table('chat_messages')->insert([
            [
                'id' => $msg1,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'sender_type' => 'npc',
                'entry_type' => 'dialogue',
                'sender_id' => $npcId,
                'sender_name' => '呼救女子',
                'character_id' => $charId,
                'source_locale' => 'en',
                'content' => 'Please help me...',
                'star_timestamp' => $t1,
                'created_at' => $now,
            ],
            [
                'id' => $msg2,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'sender_type' => 'npc',
                'entry_type' => 'dialogue',
                'sender_id' => $npcId,
                'sender_name' => '安娜',
                'character_id' => $charId,
                'source_locale' => 'en',
                'content' => 'Thank you for giving me this cloak.',
                'star_timestamp' => $t2,
                'created_at' => $now,
            ],
        ]);
        DB::table('story_participants')->insert([
            [
                'message_id' => $msg1,
                'entity_type' => 'npc',
                'entity_id' => $npcId,
                'world_id' => 'world_medieval',
                'participant_role' => 'speaker',
                'star_timestamp' => $t1,
                'created_at' => $now,
            ],
            [
                'message_id' => $msg2,
                'entity_type' => 'npc',
                'entity_id' => $npcId,
                'world_id' => 'world_medieval',
                'participant_role' => 'speaker',
                'star_timestamp' => $t2,
                'created_at' => $now,
            ],
        ]);

        // Directory search by old alias "呼救女子" finds renamed profile "安娜" with updated appearance
        $dirRes = $this->getJson('/v1/storybooks?world_id=world_medieval&entity_type=npc&locale=zh-TW&search=' . urlencode('呼救女子'))
            ->assertOk();
        $this->assertCount(1, $dirRes->json('data'));
        $this->assertSame('安娜', $dirRes->json('data.0.name'));
        $this->assertSame('年輕女性，膚色蒼白，已穿上借來的皮甲與斗篷。', $dirRes->json('data.0.appearance_summary'));

        // Reader preserves pre-rename historical sender_name on T1 and shows new name on T2
        $readerZh = $this->getJson("/v1/storybooks/npc/{$npcId}?world_id=world_medieval&locale=zh-TW")
            ->assertOk()
            ->assertJsonPath('data.profile.name', '安娜')
            ->assertJsonPath('data.profile.appearance_summary', '年輕女性，膚色蒼白，已穿上借來的皮甲與斗篷。')
            ->assertJsonPath('data.entries.0.sender_name', '呼救女子')
            ->assertJsonPath('data.entries.1.sender_name', '安娜');
        $this->assertSame('Anna', $readerZh->json('data.profile.canonical_name'));

        $this->getJson("/v1/storybooks/npc/{$npcId}?world_id=world_medieval&locale=en")
            ->assertOk()
            ->assertJsonPath('data.profile.name', 'Anna')
            ->assertJsonPath('data.profile.appearance_summary', 'Young pale-skinned woman wearing borrowed leather armor and a wool cloak.')
            ->assertJsonPath('data.entries.0.sender_name', 'Woman Crying for Help')
            ->assertJsonPath('data.entries.1.sender_name', 'Anna');
    }

    public function test_authenticated_user_bookmarks_favorites_progress_lww_sync_and_four_tier_sorting(): void
    {
        $now = now('UTC');
        $charId1 = '01JFSBCHAR000000000000001';
        $charId2 = '01JFSBCHAR000000000000002';
        $ts1100 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 30]);

        DB::table('player_characters')->insert([
            [
                'id' => $charId1,
                'user_sub' => 'reader-sub-1',
                'world_id' => 'world_medieval',
                'name' => '旅人一號',
                'is_active' => true,
                'appearance_template' => 'ordinary',
                'visibility_profile' => json_encode(['race' => '人類'], JSON_UNESCAPED_UNICODE),
                'identity_card' => json_encode(['backstory' => ''], JSON_UNESCAPED_UNICODE),
                'current_star_timestamp' => $ts1100,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $charId2,
                'user_sub' => 'reader-sub-2',
                'world_id' => 'world_medieval',
                'name' => '旅人二號',
                'is_active' => true,
                'appearance_template' => 'ordinary',
                'visibility_profile' => json_encode(['race' => '精靈'], JSON_UNESCAPED_UNICODE),
                'identity_card' => json_encode(['backstory' => ''], JSON_UNESCAPED_UNICODE),
                'current_star_timestamp' => $ts1100,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Unauthenticated requests are rejected with 401
        $this->putJson("/v1/storybooks/character/{$charId1}/favorite", ['is_favorited' => true])->assertStatus(401);
        $this->postJson('/v1/storybooks/sync', ['states' => [], 'bookmarks' => []])->assertStatus(401);

        $headersUserA = ['X-User-Sub' => 'reader-sub-1'];
        $headersUserB = ['X-User-Sub' => 'reader-sub-2'];

        // 1. User A favorites npc-knight at t=2000, then an older t=1000 unfavorite must NOT overwrite
        $this->withHeaders($headersUserA)
            ->putJson('/v1/storybooks/npc/npc-knight/favorite', [
                'is_favorited' => true,
                'updated_at_ms' => 2000,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_favorited', true)
            ->assertJsonPath('data.favorited_updated_at', 2000);

        $this->withHeaders($headersUserA)
            ->putJson('/v1/storybooks/npc/npc-knight/favorite', [
                'is_favorited' => false,
                'updated_at_ms' => 1000,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_favorited', true);

        // 2. User A adds manual bookmark on charId1 and auto progress on charId2
        $bmRes = $this->withHeaders($headersUserA)
            ->postJson("/v1/storybooks/character/{$charId1}/bookmarks", [
                'message_id' => '01JFMSGMANUAL000000000001',
                'star_timestamp' => $ts1100,
                'note' => '初遇酒館',
                'excerpt' => '壁爐裡火光搖曳。',
                'updated_at_ms' => 3000,
            ])
            ->assertOk()
            ->assertJsonPath('data.note', '初遇酒館');
        $bmId = (string) $bmRes->json('data.id');

        $this->withHeaders($headersUserA)
            ->putJson("/v1/storybooks/character/{$charId2}/progress", [
                'message_id' => '01JFMSGPROG00000000000002',
                'star_timestamp' => $ts1100 + 5,
                'updated_at_ms' => 2500,
            ])
            ->assertOk()
            ->assertJsonPath('data.last_read_message_id', '01JFMSGPROG00000000000002');

        // 3. Directory 4-tier sorting: favorited (npc-knight) -> manual bookmark (charId1) -> auto ribbon (charId2) -> others (npc-innkeeper)
        $dirRes = $this->withHeaders($headersUserA)
            ->getJson('/v1/storybooks?world_id=world_medieval&locale=zh-TW')
            ->assertOk();
        $ids = array_map(static fn (array $row): string => (string) $row['entity_id'], $dirRes->json('data'));
        $this->assertSame('npc-knight', $ids[0]);
        $this->assertSame($charId1, $ids[1]);
        $this->assertSame($charId2, $ids[2]);
        $this->assertSame('npc-innkeeper', $ids[3]);
        $this->assertStringNotContainsString('reader-sub-1', json_encode($dirRes->json()));

        // 4. Another user cannot delete User A's bookmark
        $this->withHeaders($headersUserB)
            ->deleteJson("/v1/storybooks/bookmarks/{$bmId}")
            ->assertStatus(403);

        // 5. Sync endpoint merges guest offline changes via LWW & union across distinct messages
        $syncRes = $this->withHeaders($headersUserA)
            ->postJson('/v1/storybooks/sync', [
                'world_id' => 'world_medieval',
                'states' => [
                    // Newer unfavorite on npc-knight (t=5000 > 2000) wins; older progress on charId2 (t=1500 < 2500) is ignored
                    [
                        'entity_type' => 'npc',
                        'entity_id' => 'npc-knight',
                        'is_favorited' => false,
                        'favorited_updated_at' => 5000,
                    ],
                    [
                        'entity_type' => 'character',
                        'entity_id' => $charId2,
                        'last_read_message_id' => '01JFMSGOLD000000000000099',
                        'last_read_star_timestamp' => $ts1100,
                        'progress_updated_at' => 1500,
                    ],
                    [
                        'entity_type' => 'npc',
                        'entity_id' => 'npc-innkeeper',
                        'is_favorited' => true,
                        'favorited_updated_at' => 6000,
                    ],
                ],
                'bookmarks' => [
                    // Tombstone delete of existing bookmark with newer ts (t=5500 > 3000) + new union bookmark on npc-innkeeper
                    [
                        'entity_type' => 'character',
                        'entity_id' => $charId1,
                        'message_id' => '01JFMSGMANUAL000000000001',
                        'is_deleted' => true,
                        'updated_at' => 5500,
                    ],
                    [
                        'entity_type' => 'npc',
                        'entity_id' => 'npc-innkeeper',
                        'message_id' => '01JFMSGNEWBM0000000000002',
                        'star_timestamp' => $ts1100 + 10,
                        'note' => '艾琳的湯',
                        'updated_at' => 6100,
                    ],
                ],
            ])
            ->assertOk();

        $bookmarks = $syncRes->json('data.bookmarks');
        $this->assertCount(1, $bookmarks);
        $this->assertSame('01JFMSGNEWBM0000000000002', $bookmarks[0]['message_id']);

        // Reader endpoint returns synced reading_state & bookmarks for User A
        $readerRes = $this->withHeaders($headersUserA)
            ->getJson("/v1/storybooks/npc/npc-innkeeper?world_id=world_medieval&locale=zh-TW")
            ->assertOk();
        $this->assertTrue($readerRes->json('data.reading_state.is_favorited'));
        $this->assertCount(1, $readerRes->json('data.bookmarks'));
        $this->assertSame('艾琳的湯', $readerRes->json('data.bookmarks.0.note'));

        $readerChar2 = $this->withHeaders($headersUserA)
            ->getJson("/v1/storybooks/character/{$charId2}?world_id=world_medieval&locale=zh-TW")
            ->assertOk();
        $this->assertSame('01JFMSGPROG00000000000002', $readerChar2->json('data.reading_state.last_read_message_id'));
    }
}
