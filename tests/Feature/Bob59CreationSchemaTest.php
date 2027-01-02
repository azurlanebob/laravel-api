<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class Bob59CreationSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_bob59_schema_columns_macro_region_causality_and_creator_ownership(): void
    {
        $this->assertTrue(Schema::hasColumns('npcs', ['aliases', 'created_by_user_sub', 'created_by_character_id']));
        $this->assertTrue(Schema::hasColumns('locations', ['description', 'created_by_user_sub', 'created_by_character_id']));
        $this->assertTrue(Schema::hasColumns('regions', [
            'translations',
            'macro_terrain',
            'min_x',
            'max_x',
            'min_y',
            'max_y',
            'created_by_user_sub',
            'created_star_timestamp',
        ]));

        $ts1080 = StarCalendar::toTimestamp(['year' => 1080, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]);
        $ts1100 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]);
        $ts1120 = StarCalendar::toTimestamp(['year' => 1120, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]);

        DB::table('regions')->insert([
            'id' => 'region-macro-forest',
            'world_id' => World::DEFAULT_WORLD_ID,
            'name' => '幽暗古林',
            'translations' => json_encode(['en' => 'Ancient Shadow Forest', 'zh-TW' => '幽暗古林']),
            'default_calendar_id' => 'orion',
            'macro_terrain' => 'forest',
            'min_x' => 1000,
            'max_x' => 7000,
            'min_y' => 1000,
            'max_y' => 7000,
            'created_by_user_sub' => 'user-creator-a',
            'created_star_timestamp' => $ts1100,
        ]);

        DB::table('locations')->insert([
            'id' => 'loc-forest-outskirts-1',
            'world_id' => World::DEFAULT_WORLD_ID,
            'region_id' => 'region-macro-forest',
            'canonical_name' => 'Ancient Shadow Forest · Edge',
            'name' => '幽暗古林・林緣',
            'subtitle' => '外圍 1 區',
            'description' => '古木參天的幽暗林緣。',
            'security_level' => 'dangerous',
            'traffic_level' => 'low',
            'environment_type' => 'harsh',
            'location_kind' => 'outskirts',
            'map_icon' => '🌲',
            'center_x' => 1500,
            'center_y' => 1500,
            'center_z' => 0,
            'min_x' => 1000,
            'max_x' => 2000,
            'min_y' => 1000,
            'max_y' => 2000,
            'min_z' => -10,
            'max_z' => 90,
            'chunk_x' => 1,
            'chunk_y' => 1,
            'is_dynamic' => true,
            'created_by_user_sub' => 'user-creator-a',
            'created_star_timestamp' => $ts1100,
        ]);

        // Before T=1100 (at 1080): macro region and its outskirts are hidden by <= T causality
        $map1080 = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts1080}&locale=zh-TW")
            ->assertOk();
        $this->assertNotContains('region-macro-forest', array_column($map1080->json('data.regions'), 'id'));
        $this->assertNotContains('loc-forest-outskirts-1', array_column($map1080->json('data.locations'), 'id'));

        // At T=1120 as creator: both appear and can_edit is true
        $map1120Creator = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts1120}&locale=zh-TW", [
            'X-User-Sub' => 'user-creator-a',
        ])->assertOk();
        $region = collect($map1120Creator->json('data.regions'))->firstWhere('id', 'region-macro-forest');
        $this->assertNotNull($region);
        $this->assertSame('forest', $region['macro_terrain']);
        $this->assertSame(1000, $region['min_x']);
        $this->assertSame(7000, $region['max_x']);

        $locCreator = collect($map1120Creator->json('data.locations'))->firstWhere('id', 'loc-forest-outskirts-1');
        $this->assertNotNull($locCreator);
        $this->assertTrue($locCreator['can_edit']);
        $this->assertSame('古木參天的幽暗林緣。', $locCreator['description']);

        // At T=1120 as another user: can_edit is false
        $map1120Other = $this->getJson("/v1/worlds/world_medieval/map?as_of_star_timestamp={$ts1120}&locale=zh-TW", [
            'X-User-Sub' => 'user-other-b',
        ])->assertOk();
        $locOther = collect($map1120Other->json('data.locations'))->firstWhere('id', 'loc-forest-outskirts-1');
        $this->assertNotNull($locOther);
        $this->assertFalse($locOther['can_edit']);
    }
}
