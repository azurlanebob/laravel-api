<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\PlayerIdentity\Models\NpcMemorySummary;
use App\Modules\PlayerIdentity\Models\NpcPlayerRelationship;
use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class NpcPersonalityAndRelationshipTest extends TestCase
{
    use RefreshDatabase;

    public function test_bob16_schema_columns_and_tables_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('npcs', [
            'short_term_goal',
            'surface_persona',
            'anomalies',
            'outward_demeanor',
            'inner_motivation',
        ]));

        $innkeeper = DB::table('npcs')->where('id', 'npc-innkeeper')->first();
        $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
        $this->assertNotNull($innkeeper);
        $this->assertNotNull($knight);
        $this->assertNotEmpty($innkeeper->outward_demeanor);
        $this->assertNotEmpty($innkeeper->inner_motivation);
        $this->assertNotEmpty($knight->outward_demeanor);
        $this->assertNotEmpty($knight->inner_motivation);

        $world = DB::table('worlds')->where('id', 'world_medieval')->first();
        $this->assertNotNull($world);
        $genreRules = json_decode((string) $world->genre_rules, true);
        $residents = collect($genreRules['initial_residents'] ?? [])->keyBy('id');
        $this->assertNotEmpty($residents->get('npc-innkeeper')['outward_demeanor'] ?? '');
        $this->assertNotEmpty($residents->get('npc-innkeeper')['inner_motivation'] ?? '');
        $this->assertNotEmpty($residents->get('npc-knight')['outward_demeanor'] ?? '');
        $this->assertNotEmpty($residents->get('npc-knight')['inner_motivation'] ?? '');

        $this->assertTrue(Schema::hasColumn('npc_character_knowledge', 'visibility'));

        $this->assertTrue(Schema::hasColumns('npc_player_relationships', [
            'id',
            'world_id',
            'npc_id',
            'target_character_id',
            'acquaintance_status',
            'affinity',
            'impression_tags',
            'recent_thoughts',
            'last_interaction_star_timestamp',
        ]));

        $this->assertTrue(Schema::hasColumns('npc_memory_summaries', [
            'id',
            'world_id',
            'npc_id',
            'target_character_id',
            'summary',
            'recent_events',
            'recent_window_size',
            'summarized_up_to_message_id',
            'summarized_up_to_star_timestamp',
        ]));
    }

    public function test_legacy_4d_npc_backfill_preserves_legacy_keys_and_assigns_surface_persona_for_low_directness(): void
    {
        $now = now('UTC');
        DB::table('npcs')->insert([
            'id' => 'npc-legacy-4d',
            'world_id' => 'world_medieval',
            'name' => '笑面商販・馬可',
            'race' => '人類',
            'rpg_class' => '商人',
            'persona_prompt' => '表面和氣生財，實則精明算計。',
            'speaking_style' => '客套圓滑',
            'personality_profile' => json_encode([
                'suspicion_level' => 80,
                'warmth' => 70,
                'curiosity' => 60,
                'directness' => 25,
                'traits' => ['精打細算'],
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Re-run the BOB-16 migration up() to verify idempotent backfill on existing legacy 4D rows
        $migration = require database_path('migrations/2026_12_22_000015_add_npc_6d_relationships_and_memory_summaries.php');
        $migration->up();

        $migrated = DB::table('npcs')->where('id', 'npc-legacy-4d')->first();
        $this->assertNotNull($migrated);
        $this->assertSame('面具圓滑、言詞保留', $migrated->surface_persona);

        $profile = json_decode((string) $migrated->personality_profile, true);
        $this->assertSame(50, $profile['courage']);
        $this->assertSame(80, $profile['suspicion']);
        $this->assertSame(80, $profile['suspicion_level']);
        $this->assertSame(60, $profile['proactivity']);
        $this->assertSame(70, $profile['altruism']);
        $this->assertSame(70, $profile['extroversion']);
        $this->assertSame(25, $profile['directness']);
        $this->assertSame('面具圓滑、言詞保留', $profile['surface_persona']);
    }

    public function test_npc_player_relationship_and_memory_summary_isolation_and_clamping(): void
    {
        $this->assertSame(20, NpcPlayerRelationship::clampDelta(99));
        $this->assertSame(-20, NpcPlayerRelationship::clampDelta(-50));
        $this->assertSame(100, NpcPlayerRelationship::clampAffinity(150));
        $this->assertSame(-100, NpcPlayerRelationship::clampAffinity(-150));

        $rel = NpcPlayerRelationship::query()->create([
            'id' => '01JREL00000000000000000001',
            'world_id' => 'world_medieval',
            'npc_id' => 'npc-innkeeper',
            'target_character_id' => '01JCHAR0000000000000000001',
            'acquaintance_status' => 'acquainted',
            'affinity' => 35,
            'impression_tags' => ['generous', 'polite'],
            'recent_thoughts' => ['thought 1', 'thought 2', 'thought 3', 'thought 4'],
            'last_interaction_star_timestamp' => 570241110,
        ]);

        $internal = $rel->toInternalArray();
        $this->assertSame(['thought 2', 'thought 3', 'thought 4'], $internal['recent_thoughts']);
        $this->assertSame(35, $internal['affinity']);

        $mem = NpcMemorySummary::query()->create([
            'id' => '01JMEM00000000000000000001',
            'world_id' => 'world_medieval',
            'npc_id' => 'npc-innkeeper',
            'target_character_id' => '01JCHAR0000000000000000001',
            'summary' => 'The traveler ordered warm stew and asked about misty forest rumors.',
            'recent_events' => [
                ['message_id' => '01JMSG1', 'sender_type' => 'user', 'content' => 'Hello!', 'star_timestamp' => 570241110],
            ],
            'recent_window_size' => 8,
            'summarized_up_to_message_id' => '01JMSG0',
            'summarized_up_to_star_timestamp' => 570241100,
        ]);

        $this->assertSame('01JMSG0', $mem->toInternalArray()['summarized_up_to_message_id']);
        $this->assertSame(8, $mem->toInternalArray()['recent_window_size']);
    }

    public function test_player_list_npc_knowledge_excludes_world_rumors(): void
    {
        $service = app(PlayerCharacterService::class);
        $char = $service->createCharacter('user-vis-test', [
            'age' => 21,
            'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
        ]);
        $charId = (string) $char['id'];

        $service->recordNpcKnowledge('user-vis-test', $charId, [
            'npc_id' => 'npc-innkeeper',
            'visibility' => NpcCharacterKnowledge::VISIBILITY_CHARACTER,
            'fact_category' => 'identity',
            'fact_content' => '自報姓名為「亞瑟」',
            'source_type' => 'self_disclosed',
            'source_actor_name' => '亞瑟',
        ]);

        // World-level public rumor must NOT leak into character-specific personal knowledge list
        $service->recordNpcKnowledge('user-vis-test', $charId, [
            'npc_id' => 'npc-innkeeper',
            'visibility' => NpcCharacterKnowledge::VISIBILITY_WORLD,
            'fact_category' => 'story',
            'fact_content' => '北方古橋昨晚被洪水沖毀',
            'source_type' => 'observed',
            'source_actor_name' => '港邊巡衛',
        ]);

        $list = $service->listNpcKnowledge('user-vis-test', $charId, 'npc-innkeeper');
        $this->assertCount(1, $list);
        $this->assertSame('character', $list[0]['visibility']);
        $this->assertSame('自報姓名為「亞瑟」', $list[0]['fact_content']);
    }

    public function test_bob54_7d_integrity_backfill_and_npc_to_npc_relationships(): void
    {
        $now = now('UTC');
        DB::table('npcs')->insert([
            'id' => 'npc-legacy-6d-rogue',
            'world_id' => 'world_medieval',
            'name' => '扒手・傑克',
            'race' => '人類',
            'rpg_class' => '盜賊',
            'persona_prompt' => '鬼祟的街頭扒手。',
            'speaking_style' => '閃爍其詞',
            'personality_profile' => json_encode([
                'courage' => 42,
                'suspicion' => 85,
                'proactivity' => 75,
                'altruism' => 18,
                'extroversion' => 40,
                'directness' => 22,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $migration = require database_path('migrations/2026_12_30_000031_add_npc_integrity_goals_and_relationships.php');
        $migration->up();

        $migrated = DB::table('npcs')->where('id', 'npc-legacy-6d-rogue')->first();
        $this->assertNotNull($migrated);
        $profile = json_decode((string) $migrated->personality_profile, true);
        $this->assertSame(24, $profile['integrity']);
        $this->assertSame(18, $profile['altruism']);

        // Store both character-targeted and NPC-targeted relationships with trust & subjective evaluation
        $charRel = NpcPlayerRelationship::query()->create([
            'id' => '01JREL00000000000000000011',
            'world_id' => 'world_medieval',
            'npc_id' => 'npc-innkeeper',
            'target_type' => NpcPlayerRelationship::TARGET_TYPE_CHARACTER,
            'target_character_id' => '01JCHAR0000000000000000009',
            'acquaintance_status' => 'familiar',
            'affinity' => 55,
            'trust' => -35,
            'evaluation_summary' => '喜歡聽他說笑話，但絕不能讓他經手酒館錢匣。',
            'short_term_agenda' => '留意他今晚是否會付清上週酒錢。',
            'pending_hook' => '追問上週那筆酒錢的下落',
            'pending_debt' => 15,
            'pending_debt_currency_id' => 'orion_standard',
        ]);
        $npcRel = NpcPlayerRelationship::query()->create([
            'id' => '01JREL00000000000000000012',
            'world_id' => 'world_medieval',
            'npc_id' => 'npc-innkeeper',
            'target_type' => NpcPlayerRelationship::TARGET_TYPE_NPC,
            'target_character_id' => 'npc-dyn-01JF0000000000000000000001',
            'acquaintance_status' => 'hostile',
            'affinity' => -50,
            'trust' => -80,
            'evaluation_summary' => '手腳不乾淨的街頭混混，進店得盯緊錢箱。',
        ]);

        $this->assertSame(-35, $charRel->toInternalArray()['trust']);
        $this->assertSame(15, $charRel->toInternalArray()['pending_debt']);
        $this->assertSame('npc', $npcRel->toInternalArray()['target_type']);
        $this->assertSame(-80, $npcRel->toInternalArray()['trust']);
    }
}
