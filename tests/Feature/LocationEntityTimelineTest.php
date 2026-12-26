<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Support\StarCalendar;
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
            'subtitle',
            'subtitle_translations',
            'translations',
            'aliases',
            'security_level',
            'traffic_level',
            'environment_type',
            'location_kind',
            'building_size',
            'construction_start_star_timestamp',
            'built_at_star_timestamp',
            'map_icon',
            'center_x',
            'center_y',
            'center_z',
            'min_x',
            'max_x',
            'min_y',
            'max_y',
            'min_z',
            'max_z',
            'chunk_x',
            'chunk_y',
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
        $baseTs = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);
        $tEarly = $baseTs + 10000;
        $tFire = $baseTs + 50000;
        $tLate = $baseTs + 60000;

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
                'effective_star_timestamp' => $tFire,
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
                'effective_star_timestamp' => $tFire,
                'created_at' => $now,
            ],
        ]);

        // List locations
        $this->getJson('/v1/worlds/world_medieval/locations')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'loc-blacksmith-forge');

        // Earlier timeline (T < fire, after built_at 1050) MUST still see intact tavern and initial visual only
        $early = $this->getJson("/v1/locations/loc-harbor-tavern/state?as_of_star_timestamp={$tEarly}&locale=zh-TW")
            ->assertOk();
        $early->assertJsonPath('data.status', 'intact');
        $early->assertJsonPath('data.visual_url', 'https://cdn.azurlane.uk/locations/loc-harbor-tavern/0_intact.jpg');

        $earlyVisuals = $this->getJson("/v1/locations/loc-harbor-tavern/visuals?as_of_star_timestamp={$tEarly}")
            ->assertOk();
        $this->assertCount(1, $earlyVisuals->json('data'));
        $this->assertArrayNotHasKey('visual_prompt', $earlyVisuals->json('data.0'));

        // Later timeline (T >= fire) sees charred ruins & ruins visual
        $late = $this->getJson("/v1/locations/loc-harbor-tavern/state?as_of_star_timestamp={$tLate}&locale=zh-TW")
            ->assertOk();
        $late->assertJsonPath('data.status', 'ruins');
        $late->assertJsonPath('data.summary', '一場大火將港邊酒館化為焦黑廢墟。');
        $late->assertJsonPath('data.visual_url', 'https://cdn.azurlane.uk/locations/loc-harbor-tavern/50000_ruins.jpg');
    }
}
