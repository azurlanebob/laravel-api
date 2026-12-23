<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\World\Models\WorldEntityState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ItemAndLocationTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_starter_creation_and_seeder_append_acquired_events_and_expose_provenance_timeline(): void
    {
        $headers = ['X-User-Sub' => 'user-prov-1', 'X-User-Name' => '旅人'];
        $createRes = $this->postJson('/v1/characters', [
            'age' => 24,
            'starting_star_time' => ['year' => 1100, 'month' => 2, 'day' => 5, 'hour' => 8, 'minute' => 0],
            'visibility_profile' => [
                'race' => '人類',
                'visible_equipment' => ['木製旅杖'],
            ],
        ], $headers)->assertCreated();

        $staffId = (string) $createRes->json('data.inventories.0.id');
        $this->assertNotSame('', $staffId);

        // Initial acquisition MUST be appended to world_entity_states
        $this->assertDatabaseHas('world_entity_states', [
            'world_id' => 'world_medieval',
            'entity_type' => WorldEntityState::ENTITY_ITEM,
            'entity_id' => $staffId,
            'status' => 'acquired',
        ]);

        // Default NPC trackable weapon seeded by EconomySeeder MUST also have an acquired event
        $knightSword = DB::table('inventories')
            ->where('world_id', 'world_medieval')
            ->where('owner_type', 'npc')
            ->where('owner_id', 'npc-knight')
            ->where('template_id', 'tpl_rune_longsword')
            ->first();
        $this->assertNotNull($knightSword);
        $this->assertDatabaseHas('world_entity_states', [
            'world_id' => 'world_medieval',
            'entity_type' => WorldEntityState::ENTITY_ITEM,
            'entity_id' => $knightSword->id,
            'status' => 'acquired',
        ]);

        // Create a split child gold bar + thief theft + melting history to test provenance & causality
        $parentGoldId = strtoupper((string) Str::ulid());
        $childGoldId = strtoupper((string) Str::ulid());
        $thiefId = 'npc-dyn-thief-01';
        $now = now('UTC');

        DB::table('npcs')->insert([
            'id' => $thiefId,
            'world_id' => 'world_medieval',
            'name' => '暗巷扒手・維克斯',
            'race' => '人類',
            'rpg_class' => '盜賊',
            'persona_prompt' => 'SECRET_PERSONA_SHOULD_NOT_LEAK',
            'speaking_style' => '輕快',
            'life_goal' => 'SECRET_LIFE_GOAL_SHOULD_NOT_LEAK',
            'surface_persona' => 'SECRET_SURFACE_MASK_SHOULD_NOT_LEAK',
            'personality_profile' => json_encode(['courage' => 45, 'suspicion' => 88, 'altruism' => 15, 'directness' => 20]),
            'mobility' => 'anchored',
            'home_location' => '港邊酒館',
            'appearance_summary' => '披著灰褐連帽斗篷的削瘦身影',
            'is_dynamic' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('inventories')->insert([
            [
                'id' => $parentGoldId,
                'world_id' => 'world_medieval',
                'owner_type' => 'character',
                'owner_id' => (string) $createRes->json('data.id'),
                'template_id' => 'tpl_gold_bar',
                'custom_name' => 'Gold Bar',
                'original_name' => '金塊',
                'source_locale' => 'zh-TW',
                'translations' => json_encode(['en' => 'Gold Bar', 'zh-TW' => '金塊'], JSON_UNESCAPED_UNICODE),
                'category' => 'currency_item',
                'quantity' => 3,
                'item_status' => 'intact',
                'acquired_star_timestamp' => 10000,
                'updated_star_timestamp' => 11000,
                'is_trackable' => true,
                'condition_score' => 100,
                'terminated_star_timestamp' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $childGoldId,
                'world_id' => 'world_medieval',
                'owner_type' => 'npc',
                'owner_id' => $thiefId,
                'template_id' => 'tpl_gold_bar',
                'custom_name' => 'Gold Bar',
                'original_name' => '金塊',
                'source_locale' => 'zh-TW',
                'translations' => json_encode(['en' => 'Gold Bar', 'zh-TW' => '金塊'], JSON_UNESCAPED_UNICODE),
                'category' => 'currency_item',
                'quantity' => 2,
                'item_status' => 'melted',
                'acquired_star_timestamp' => 11000,
                'updated_star_timestamp' => 15000,
                'is_trackable' => true,
                'condition_score' => 80,
                'terminated_star_timestamp' => 15000,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('world_entity_states')->insert([
            [
                'id' => '01JPROV0000000000000000001',
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $parentGoldId,
                'status' => 'acquired',
                'state_payload' => json_encode(['to_owner' => ['owner_type' => 'character', 'owner_id' => (string) $createRes->json('data.id')]]),
                'summary_en' => 'Gold Bar was acquired.',
                'summary_original' => '取得「金塊」。',
                'summary_translations' => json_encode(['en' => 'Gold Bar was acquired.', 'zh-TW' => '取得「金塊」。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'en',
                'effective_star_timestamp' => 10000,
                'created_at' => $now,
            ],
            [
                'id' => '01JPROV0000000000000000002',
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $childGoldId,
                'status' => 'acquired',
                'state_payload' => json_encode([
                    'parent_inventory_id' => $parentGoldId,
                    'split_quantity' => 2,
                    'to_owner' => ['owner_type' => 'location', 'owner_id' => 'loc-harbor-tavern'],
                ]),
                'summary_en' => 'A batch of 2 Gold Bar was split off.',
                'summary_original' => '拆分取得 2 份「金塊」。',
                'summary_translations' => json_encode(['en' => 'A batch of 2 Gold Bar was split off.', 'zh-TW' => '拆分取得 2 份「金塊」。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'en',
                'effective_star_timestamp' => 11000,
                'created_at' => $now,
            ],
            [
                'id' => '01JPROV0000000000000000003',
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $childGoldId,
                'status' => 'dropped',
                'state_payload' => json_encode([
                    'to_owner' => ['owner_type' => 'location', 'owner_id' => 'loc-harbor-tavern'],
                    'location_id' => 'loc-harbor-tavern',
                    'placement_state' => 'on_ground',
                ]),
                'summary_en' => 'Gold Bar was dropped at Harbor Tavern.',
                'summary_original' => '「金塊」遺落於港邊酒館地上。',
                'summary_translations' => json_encode(['en' => 'Gold Bar was dropped at Harbor Tavern.', 'zh-TW' => '「金塊」遺落於港邊酒館地上。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'en',
                'effective_star_timestamp' => 11500,
                'created_at' => $now,
            ],
            [
                'id' => '01JPROV0000000000000000004',
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $childGoldId,
                'status' => 'stolen',
                'state_payload' => json_encode([
                    'from_owner' => ['owner_type' => 'location', 'owner_id' => 'loc-harbor-tavern'],
                    'to_owner' => ['owner_type' => 'npc', 'owner_id' => $thiefId],
                    'location_id' => 'loc-harbor-tavern',
                ]),
                'summary_en' => 'Gold Bar was snatched by Alley Cutpurse · Vex.',
                'summary_original' => '「金塊」被暗巷扒手・維克斯奪走。',
                'summary_translations' => json_encode(['en' => 'Gold Bar was snatched by Alley Cutpurse · Vex.', 'zh-TW' => '「金塊」被暗巷扒手・維克斯奪走。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'en',
                'effective_star_timestamp' => 13000,
                'created_at' => $now,
            ],
            [
                'id' => '01JPROV0000000000000000005',
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $childGoldId,
                'status' => 'melted',
                'state_payload' => json_encode(['terminated' => true]),
                'summary_en' => 'Alley Cutpurse · Vex melted down Gold Bar.',
                'summary_original' => '暗巷扒手・維克斯將「金塊」送入熔爐銷毀。',
                'summary_translations' => json_encode(['en' => 'Alley Cutpurse · Vex melted down Gold Bar.', 'zh-TW' => '暗巷扒手・維克斯將「金塊」送入熔爐銷毀。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'en',
                'effective_star_timestamp' => 15000,
                'created_at' => $now,
            ],
        ]);

        // Observer full provenance query
        $fullRes = $this->getJson("/v1/items/{$childGoldId}/timeline?locale=zh-TW")->assertOk();
        $fullRes->assertJsonPath('data.item.id', $childGoldId)
            ->assertJsonPath('data.item.is_terminated', true)
            ->assertJsonPath('data.item.status_label', '已熔毀')
            ->assertJsonPath('data.current_holder.label', '暗巷扒手・維克斯')
            ->assertJsonPath('data.parent_sources.0.inventory_id', $parentGoldId)
            ->assertJsonCount(4, 'data.timeline')
            ->assertJsonPath('data.timeline.3.event_label', '入爐熔毀');

        // Ensure zero NPC secret leakage
        $rawBody = json_encode($fullRes->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('SECRET_PERSONA_SHOULD_NOT_LEAK', $rawBody);
        $this->assertStringNotContainsString('SECRET_LIFE_GOAL_SHOULD_NOT_LEAK', $rawBody);
        $this->assertStringNotContainsString('SECRET_SURFACE_MASK_SHOULD_NOT_LEAK', $rawBody);
        $this->assertStringNotContainsString('"rpg_class"', $rawBody);

        // In-game causality query (T = 12000 < 13000): MUST NOT leak future theft or melting!
        $earlyRes = $this->getJson("/v1/items/{$childGoldId}/timeline?locale=zh-TW&as_of_star_timestamp=12000")->assertOk();
        $earlyRes->assertJsonCount(2, 'data.timeline')
            ->assertJsonPath('data.item.is_terminated', false)
            ->assertJsonPath('data.current_holder.owner_type', 'location');

        // Before acquisition (T = 9000 < 11000): returns 404
        $this->getJson("/v1/items/{$childGoldId}/timeline?as_of_star_timestamp=9000")->assertStatus(404);
    }

    public function test_location_timeline_integrates_structure_and_weather_with_causality_isolation(): void
    {
        $now = now('UTC');
        DB::table('world_entity_states')->insert([
            [
                'id' => '01JLOCTL000000000000000001',
                'world_id' => 'world_medieval',
                'entity_type' => WorldEntityState::ENTITY_LOCATION_WEATHER,
                'entity_id' => 'loc-harbor-tavern',
                'status' => 'heavy_rain',
                'state_payload' => json_encode([
                    'weather' => '傾盆大雨',
                    'weather_key' => 'heavy_rain',
                    'weather_translations' => ['en' => 'Torrential Downpour', 'zh-TW' => '傾盆大雨'],
                    'duration_minutes' => 2880,
                    'ends_at_star_timestamp' => 22880,
                ], JSON_UNESCAPED_UNICODE),
                'summary_en' => 'Torrential Downpour began over Harbor Tavern.',
                'summary_original' => '港邊酒館降下傾盆大雨。',
                'summary_translations' => json_encode(['en' => 'Torrential Downpour began over Harbor Tavern.', 'zh-TW' => '港邊酒館降下傾盆大雨。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'zh-TW',
                'is_major_event' => false,
                'effective_star_timestamp' => 20000,
                'created_at' => $now,
            ],
            [
                'id' => '01JLOCTL000000000000000002',
                'world_id' => 'world_medieval',
                'entity_type' => WorldEntityState::ENTITY_LOCATION,
                'entity_id' => 'loc-harbor-tavern',
                'status' => 'ruins',
                'state_payload' => json_encode([]),
                'summary_en' => 'A fire turned Harbor Tavern into ruins.',
                'summary_original' => '一場大火使港邊酒館化為焦黑廢墟。',
                'summary_translations' => json_encode(['en' => 'A fire turned Harbor Tavern into ruins.', 'zh-TW' => '一場大火使港邊酒館化為焦黑廢墟。'], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'zh-TW',
                'is_major_event' => true,
                'effective_star_timestamp' => 30000,
                'created_at' => $now,
            ],
        ]);

        // At T = 21000: heavy_rain is active, future ruins (30000) is hidden
        $midRes = $this->getJson('/v1/locations/loc-harbor-tavern/timeline?locale=zh-TW&as_of_star_timestamp=21000')->assertOk();
        $midRes->assertJsonCount(1, 'data.timeline')
            ->assertJsonPath('data.timeline.0.category', 'weather')
            ->assertJsonPath('data.timeline.0.is_active', true)
            ->assertJsonPath('data.active_weather.weather_key', 'heavy_rain')
            ->assertJsonPath('data.active_weather.duration_minutes', 2880);

        // Observer mode (no as_of_star_timestamp): returns both weather and structure events in English
        $fullRes = $this->getJson('/v1/locations/loc-harbor-tavern/timeline?locale=en')->assertOk();
        $fullRes->assertJsonCount(2, 'data.timeline')
            ->assertJsonPath('data.timeline.0.weather_label', 'Torrential Downpour')
            ->assertJsonPath('data.timeline.1.category', 'structure')
            ->assertJsonPath('data.timeline.1.status', 'ruins');
    }
}
