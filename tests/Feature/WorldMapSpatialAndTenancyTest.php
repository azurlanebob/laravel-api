<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class WorldMapSpatialAndTenancyTest extends TestCase
{
    use RefreshDatabase;

    public function test_spatial_schema_vehicle_templates_and_tenancy_map_projection(): void
    {
        $this->assertTrue(Schema::hasColumns('player_characters', [
            'pos_x', 'pos_y', 'pos_z', 'last_heading', 'travel_mode',
        ]));
        $this->assertTrue(Schema::hasColumn('npcs', 'mobility_profile'));

        // Vehicle templates seeded in item_templates
        $this->assertDatabaseHas('item_templates', [
            'world_id' => World::DEFAULT_WORLD_ID,
            'code' => 'travel_carriage',
            'category' => 'vehicle',
            'is_trackable' => true,
        ]);

        // Duplicate location names like "一般道路" are allowed once uq_locations_world_name is removed
        DB::table('locations')->insert([
            [
                'id' => 'loc-road-north-1',
                'world_id' => World::DEFAULT_WORLD_ID,
                'canonical_name' => 'Normal Road',
                'name' => '一般道路',
                'subtitle' => '港邊北境路段',
                'center_x' => 0,
                'center_y' => 2000,
                'center_z' => 0,
                'min_x' => -500,
                'max_x' => 500,
                'min_y' => 1500,
                'max_y' => 2500,
                'min_z' => -10,
                'max_z' => 40,
                'chunk_x' => 0,
                'chunk_y' => 2,
                'map_icon' => '🛤️',
                'created_star_timestamp' => StarCalendar::toTimestamp(['year' => 1090, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]),
            ],
            [
                'id' => 'loc-road-east-1',
                'world_id' => World::DEFAULT_WORLD_ID,
                'canonical_name' => 'Normal Road',
                'name' => '一般道路',
                'subtitle' => '王都東境官道',
                'center_x' => 8000,
                'center_y' => 0,
                'center_z' => 0,
                'min_x' => 7500,
                'max_x' => 8500,
                'min_y' => -500,
                'max_y' => 500,
                'min_z' => -10,
                'max_z' => 40,
                'chunk_x' => 8,
                'chunk_y' => 0,
                'map_icon' => '🛤️',
                'created_star_timestamp' => StarCalendar::toTimestamp(['year' => 1095, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]),
            ],
        ]);

        // Star Year 400 (< built_at 1050 of Harbor Tavern): tavern MUST NOT appear on map; natural places DO appear;
        // creating character at Harbor Tavern in Star Year 400 places them at clearing (0, 0, 0)
        $ts400 = StarCalendar::toTimestamp(['year' => 400, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]);
        $map400 = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts400}&locale=zh-TW")
            ->assertOk();
        $ids400 = array_column($map400->json('data.locations'), 'id');
        $this->assertContains('loc-misty-forest', $ids400);
        $this->assertNotContains('loc-harbor-tavern', $ids400);
        $this->assertNotContains('loc-road-north-1', $ids400);

        $headers = ['X-User-Sub' => 'user-year400', 'X-User-Name' => '古紀旅人'];
        $charRes = $this->postJson('/v1/characters', [
            'age' => 25,
            'starting_location' => '港邊酒館',
            'starting_star_time' => ['year' => 400, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
        ], $headers)->assertCreated();
        $charRes->assertJsonPath('data.starting_location', '港邊空地')
            ->assertJsonPath('data.pos_x', 0)
            ->assertJsonPath('data.pos_y', 0)
            ->assertJsonPath('data.pos_z', 0);

        // Star Year 1049 Month 10 (< built_at 1050, >= construction_start): Harbor Tavern is under_construction
        $ts1049 = StarCalendar::toTimestamp(['year' => 1049, 'month' => 10, 'day' => 1, 'hour' => 8, 'minute' => 0]);
        $map1049 = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts1049}&locale=zh-TW")
            ->assertOk();
        $tavern1049 = collect($map1049->json('data.locations'))->firstWhere('id', 'loc-harbor-tavern');
        $this->assertNotNull($tavern1049);
        $this->assertSame('under_construction', $tavern1049['lifecycle_status']);
        $this->assertSame('🚧', $tavern1049['map_icon']);

        // Append Era 2 tenancy on loc-harbor-tavern at Star Year 1120 (Tavern -> Blacksmith Forge)
        $ts1120 = StarCalendar::toTimestamp(['year' => 1120, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);
        DB::table('world_entity_states')->insert([
            'id' => '01JFERATEST000000000000002',
            'world_id' => World::DEFAULT_WORLD_ID,
            'entity_type' => WorldEntityState::ENTITY_LOCATION_TENANCY,
            'entity_id' => 'loc-harbor-tavern',
            'status' => 'active',
            'prerequisite_status' => 'intact',
            'state_payload' => json_encode([
                'business_type' => 'blacksmith',
                'name' => '海風打鐵鋪',
                'canonical_name' => 'Sea Breeze Forge',
                'translations' => ['en' => 'Sea Breeze Forge', 'zh-TW' => '海風打鐵鋪'],
                'map_icon' => '⚒️',
                'environment_type' => 'indoor',
                'prep_days' => 5,
            ], JSON_UNESCAPED_UNICODE),
            'summary_en' => 'Converted into Sea Breeze Forge after 5 days of refitting.',
            'summary_original' => '經過五日整修換裝，頂讓為海風打鐵鋪。',
            'effective_star_timestamp' => $ts1120,
            'created_at' => now('UTC'),
        ]);

        // Star Year 1100 still sees Harbor Tavern icon 🍺
        $ts1100 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 30]);
        $map1100 = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts1100}&locale=zh-TW")
            ->assertOk();
        $tavern1100 = collect($map1100->json('data.locations'))->firstWhere('id', 'loc-harbor-tavern');
        $this->assertSame('港邊酒館', $tavern1100['display_name']);
        $this->assertSame('🍺', $tavern1100['map_icon']);

        // Star Year 1125 sees Sea Breeze Forge icon ⚒️ at the same physical shell
        $ts1125 = StarCalendar::toTimestamp(['year' => 1125, 'month' => 1, 'day' => 1, 'hour' => 12, 'minute' => 0]);
        $map1125 = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts1125}&locale=zh-TW")
            ->assertOk();
        $tavern1125 = collect($map1125->json('data.locations'))->firstWhere('id', 'loc-harbor-tavern');
        $this->assertSame('海風打鐵鋪', $tavern1125['display_name']);
        $this->assertSame('⚒️', $tavern1125['map_icon']);
    }
}
