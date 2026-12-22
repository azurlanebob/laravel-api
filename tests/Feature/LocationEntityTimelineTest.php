<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class LocationEntityTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_locations_entity_states_and_visuals_schema_and_seeders(): void
    {
        $this->assertTrue(Schema::hasColumns('locations', [
            'id',
            'world_id',
            'region_id',
            'canonical_name',
            'name',
            'translations',
            'aliases',
            'security_level',
            'traffic_level',
            'environment_type',
            'default_status',
            'visual_seed',
            'visual_seed_prompt',
            'is_dynamic',
            'created_star_timestamp',
        ]));

        $this->assertTrue(Schema::hasColumns('world_entity_states', [
            'id',
            'world_id',
            'entity_type',
            'entity_id',
            'status',
            'prerequisite_status',
            'state_payload',
            'summary_en',
            'summary_original',
            'summary_translations',
            'source_locale',
            'is_major_event',
            'effective_star_time',
            'effective_star_timestamp',
            'causal_character_id',
            'source_message_id',
            'created_at',
        ]));

        $this->assertTrue(Schema::hasColumns('location_visuals', [
            'id',
            'world_id',
            'location_id',
            'entity_state_id',
            'status',
            'visual_seed',
            'image_url',
            'visual_prompt',
            'effective_star_time',
            'effective_star_timestamp',
            'source_message_id',
            'created_at',
        ]));

        $tavern = DB::table('locations')->where('id', 'loc-harbor-tavern')->first();
        $this->assertNotNull($tavern);
        $this->assertSame('港邊酒館', $tavern->name);
        $this->assertSame('Harbor Tavern', $tavern->canonical_name);
        $this->assertSame('safe', $tavern->security_level);
        $this->assertSame('high', $tavern->traffic_level);
        $this->assertSame('indoor', $tavern->environment_type);

        $forest = DB::table('locations')->where('id', 'loc-misty-forest')->first();
        $this->assertNotNull($forest);
        $this->assertSame('dangerous', $forest->security_level);
        $this->assertSame('harsh', $forest->environment_type);
    }

    public function test_location_state_and_visuals_enforce_star_calendar_causality(): void
    {
        $now = now('UTC');
        DB::table('world_entity_states')->insert([
            [
                'id' => '01JFTIMELINE00000000000001',
                'world_id' => 'world_medieval',
                'entity_type' => 'location',
                'entity_id' => 'loc-harbor-tavern',
                'status' => 'ruins',
                'prerequisite_status' => 'intact',
                'summary_en' => 'A great fire reduced the harbor tavern to charred timber ruins.',
                'summary_original' => '一場大火將港邊酒館化為焦黑廢墟。',
                'summary_translations' => json_encode([
                    'en' => 'A great fire reduced the harbor tavern to charred timber ruins.',
                    'zh-TW' => '一場大火將港邊酒館化為焦黑廢墟。',
                ], JSON_UNESCAPED_UNICODE),
                'source_locale' => 'zh-TW',
                'is_major_event' => true,
                'effective_star_timestamp' => 50000,
                'created_at' => $now,
            ],
        ]);

        DB::table('location_visuals')->insert([
            [
                'id' => '01JFVISUAL0000000000000001',
                'world_id' => 'world_medieval',
                'location_id' => 'loc-harbor-tavern',
                'entity_state_id' => null,
                'status' => 'intact',
                'visual_seed' => 301101,
                'image_url' => 'https://cdn.azurlane.uk/locations/loc-harbor-tavern/0_intact.jpg',
                'visual_prompt' => 'secret prompt should not leak',
                'effective_star_timestamp' => 0,
                'created_at' => $now,
            ],
            [
                'id' => '01JFVISUAL0000000000000002',
                'world_id' => 'world_medieval',
                'location_id' => 'loc-harbor-tavern',
                'entity_state_id' => '01JFTIMELINE00000000000001',
                'status' => 'ruins',
                'visual_seed' => 301101,
                'image_url' => 'https://cdn.azurlane.uk/locations/loc-harbor-tavern/50000_ruins.jpg',
                'visual_prompt' => 'secret ruins prompt should not leak',
                'effective_star_timestamp' => 50000,
                'created_at' => $now,
            ],
        ]);

        // List locations
        $this->getJson('/v1/worlds/world_medieval/locations')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'loc-blacksmith-forge');

        // Earlier timeline (T = 10000 < 50000) MUST still see intact tavern and initial visual only
        $early = $this->getJson('/v1/locations/loc-harbor-tavern/state?as_of_star_timestamp=10000&locale=zh-TW')
            ->assertOk();
        $early->assertJsonPath('data.status', 'intact');
        $early->assertJsonPath('data.visual_url', 'https://cdn.azurlane.uk/locations/loc-harbor-tavern/0_intact.jpg');

        $earlyVisuals = $this->getJson('/v1/locations/loc-harbor-tavern/visuals?as_of_star_timestamp=10000')
            ->assertOk();
        $this->assertCount(1, $earlyVisuals->json('data'));
        $this->assertArrayNotHasKey('visual_prompt', $earlyVisuals->json('data.0'));

        // Later timeline (T = 60000 >= 50000) sees charred ruins & ruins visual
        $late = $this->getJson('/v1/locations/loc-harbor-tavern/state?as_of_star_timestamp=60000&locale=zh-TW')
            ->assertOk();
        $late->assertJsonPath('data.status', 'ruins');
        $late->assertJsonPath('data.summary', '一場大火將港邊酒館化為焦黑廢墟。');
        $late->assertJsonPath('data.visual_url', 'https://cdn.azurlane.uk/locations/loc-harbor-tavern/50000_ruins.jpg');
    }
}
