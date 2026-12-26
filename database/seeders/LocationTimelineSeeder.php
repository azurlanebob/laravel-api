<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\Location;
use App\Modules\World\Models\World;
use App\Modules\World\Models\WorldEntityState;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LocationTimelineSeeder extends Seeder
{
    public const int SEASON_MINUTES = 129600; // 3 months * 30 days * 1440 min

    public function run(): void
    {
        if (! Schema::hasTable('locations')) {
            return;
        }

        $now = now('UTC');
        $hasSpatialCols = Schema::hasColumn('locations', 'center_x');

        $tsBuiltTower = StarCalendar::toTimestamp(['year' => 1005, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);
        $tsBuiltTavern = StarCalendar::toTimestamp(['year' => 1050, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);
        $tsBuiltForge = StarCalendar::toTimestamp(['year' => 1062, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);
        $tsBuiltFarm = StarCalendar::toTimestamp(['year' => 1085, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);

        $locations = [
            [
                'id' => 'loc-harbor-tavern',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-port',
                'canonical_name' => 'Harbor Tavern',
                'name' => '港邊酒館',
                'subtitle' => '1F 大廳',
                'subtitle_translations' => [
                    'en' => '1F Main Hall',
                    'zh-TW' => '1F 大廳',
                    'zh-CN' => '1F 大厅',
                    'ja' => '1F ホール',
                    'ko' => '1층 홀',
                ],
                'translations' => [
                    'en' => 'Harbor Tavern',
                    'zh-TW' => '港邊酒館',
                    'zh-CN' => '港边酒馆',
                    'ja' => '港の酒場',
                    'ko' => '항구 선술집',
                    'es' => 'Taberna del Puerto',
                    'pt-BR' => 'Taverna do Porto',
                    'fr' => 'Taverne du Port',
                    'de' => 'Hafentaverne',
                    'ru' => 'Портовая таверна',
                    'id' => 'Kedai Pelabuhan',
                ],
                'aliases' => ['港邊酒館', '酒館', '星錨酒館', 'Harbor Tavern', 'Tavern', 'Star Anchor Tavern'],
                'security_level' => 'safe',
                'traffic_level' => 'high',
                'environment_type' => 'indoor',
                'location_kind' => Location::KIND_INDOOR_FLOOR,
                'building_size' => 'medium',
                'construction_start_star_timestamp' => $tsBuiltTavern - (2 * self::SEASON_MINUTES),
                'built_at_star_timestamp' => $tsBuiltTavern,
                'map_icon' => '🍺',
                'center_x' => 0,
                'center_y' => 0,
                'center_z' => 0,
                'min_x' => -10,
                'max_x' => 10,
                'min_y' => -10,
                'max_y' => 10,
                'min_z' => 0,
                'max_z' => 4,
                'chunk_x' => 0,
                'chunk_y' => 0,
                'default_status' => 'intact',
                'visual_seed' => 301101,
                'visual_seed_prompt' => 'wide establishing architectural photograph of a medieval coastal timber and stone tavern by a cobblestone harbor, weathered oak beams, arched doorway, lantern brackets',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
            [
                'id' => 'loc-misty-forest',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-frontier',
                'canonical_name' => 'Misty Forest',
                'name' => '迷霧森林',
                'subtitle' => '外圍 1 區',
                'subtitle_translations' => [
                    'en' => 'Outskirts Sector 1',
                    'zh-TW' => '外圍 1 區',
                    'zh-CN' => '外围 1 区',
                    'ja' => '外縁 1 区',
                    'ko' => '외곽 1구역',
                ],
                'translations' => [
                    'en' => 'Misty Forest',
                    'zh-TW' => '迷霧森林',
                    'zh-CN' => '迷雾森林',
                    'ja' => '霧の森',
                    'ko' => '안개 숲',
                    'es' => 'Bosque Brumoso',
                    'pt-BR' => 'Floresta Nebulosa',
                    'fr' => 'Forêt Brumeuse',
                    'de' => 'Nebelwald',
                    'ru' => 'Туманный лес',
                    'id' => 'Hutan Berkabut',
                ],
                'aliases' => ['迷霧森林', '森林', 'Misty Forest'],
                'security_level' => 'dangerous',
                'traffic_level' => 'low',
                'environment_type' => 'harsh',
                'location_kind' => Location::KIND_OUTSKIRTS,
                'building_size' => null,
                'construction_start_star_timestamp' => 0,
                'built_at_star_timestamp' => 0,
                'map_icon' => '🌲',
                'center_x' => 1800,
                'center_y' => 2400,
                'center_z' => 20,
                'min_x' => 1300,
                'max_x' => 2300,
                'min_y' => 1900,
                'max_y' => 2900,
                'min_z' => 0,
                'max_z' => 100,
                'chunk_x' => 1,
                'chunk_y' => 2,
                'default_status' => 'intact',
                'visual_seed' => 302202,
                'visual_seed_prompt' => 'wide establishing photograph of an ancient misty medieval woodland trail, towering mossy oak trees, gnarled roots, creeping ground fog',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
            [
                'id' => 'loc-misty-elven-woods',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-elven',
                'canonical_name' => 'Misty Elven Woods',
                'name' => '迷霧精靈林',
                'subtitle' => '古林深處',
                'subtitle_translations' => [
                    'en' => 'Deep Ancient Grove',
                    'zh-TW' => '古林深處',
                    'zh-CN' => '古林深处',
                    'ja' => '古林の奥地',
                    'ko' => '고대 숲 깊은 곳',
                ],
                'translations' => [
                    'en' => 'Misty Elven Woods',
                    'zh-TW' => '迷霧精靈林',
                    'zh-CN' => '迷雾精灵林',
                    'ja' => '霧のエルフの森',
                    'ko' => '안개 엘프 숲',
                    'es' => 'Bosque Élfico Brumoso',
                    'pt-BR' => 'Bosque Élfico Nebuloso',
                    'fr' => 'Bois Elfique Brumeux',
                    'de' => 'Nebeliger Elfenwald',
                    'ru' => 'Туманный эльфийский лес',
                    'id' => 'Hutan Peri Berkabut',
                ],
                'aliases' => ['迷霧精靈林', '精靈林', 'Misty Elven Woods', 'Elven Woods'],
                'security_level' => 'normal',
                'traffic_level' => 'low',
                'environment_type' => 'outdoor_mild',
                'location_kind' => Location::KIND_SECTOR,
                'building_size' => null,
                'construction_start_star_timestamp' => 0,
                'built_at_star_timestamp' => 0,
                'map_icon' => '🌿',
                'center_x' => 3800,
                'center_y' => 4800,
                'center_z' => 60,
                'min_x' => 2800,
                'max_x' => 4800,
                'min_y' => 3800,
                'max_y' => 5800,
                'min_z' => 10,
                'max_z' => 180,
                'chunk_x' => 3,
                'chunk_y' => 4,
                'default_status' => 'intact',
                'visual_seed' => 303303,
                'visual_seed_prompt' => 'wide establishing photograph of an ancient silver-barked elven grove, moss-covered carved boundary stones, soft drifting forest mist',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
            [
                'id' => 'loc-royal-magic-tower',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-capital',
                'canonical_name' => 'Royal Magic Tower',
                'name' => '王都魔法塔',
                'subtitle' => '高塔廣場',
                'subtitle_translations' => [
                    'en' => 'Spire Courtyard',
                    'zh-TW' => '高塔廣場',
                    'zh-CN' => '高塔广场',
                    'ja' => '尖塔の中庭',
                    'ko' => '첨탑 광장',
                ],
                'translations' => [
                    'en' => 'Royal Magic Tower',
                    'zh-TW' => '王都魔法塔',
                    'zh-CN' => '王都魔法塔',
                    'ja' => '王都の魔法塔',
                    'ko' => '왕도 마법탑',
                    'es' => 'Torre Mágica Real',
                    'pt-BR' => 'Torre Mágica Real',
                    'fr' => 'Tour de Magie Royale',
                    'de' => 'Königlicher Magieturm',
                    'ru' => 'Королевская башня магии',
                    'id' => 'Menara Sihir Kerajaan',
                ],
                'aliases' => ['王都魔法塔', '魔法塔', 'Royal Magic Tower', 'Magic Tower'],
                'security_level' => 'safe',
                'traffic_level' => 'medium',
                'environment_type' => 'indoor',
                'location_kind' => Location::KIND_LANDMARK,
                'building_size' => 'monumental',
                'construction_start_star_timestamp' => $tsBuiltTower - (8 * self::SEASON_MINUTES),
                'built_at_star_timestamp' => $tsBuiltTower,
                'map_icon' => '🗼',
                'center_x' => 45000,
                'center_y' => 18000,
                'center_z' => 0,
                'min_x' => 44900,
                'max_x' => 45100,
                'min_y' => 17900,
                'max_y' => 18100,
                'min_z' => 0,
                'max_z' => 80,
                'chunk_x' => 45,
                'chunk_y' => 18,
                'default_status' => 'intact',
                'visual_seed' => 304404,
                'visual_seed_prompt' => 'wide establishing photograph of a tall weathered medieval limestone spire tower, carved stone archways, cobblestone courtyard',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
            [
                'id' => 'loc-new-farmstead',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-port',
                'canonical_name' => 'New Farmstead',
                'name' => '新農場',
                'subtitle' => '麥田農舍',
                'subtitle_translations' => [
                    'en' => 'Wheatfield Barn',
                    'zh-TW' => '麥田農舍',
                    'zh-CN' => '麦田农舍',
                    'ja' => '麦畑の農舎',
                    'ko' => '밀밭 농가',
                ],
                'translations' => [
                    'en' => 'New Farmstead',
                    'zh-TW' => '新農場',
                    'zh-CN' => '新农场',
                    'ja' => '新しい農場',
                    'ko' => '새 농장',
                    'es' => 'Granja Nueva',
                    'pt-BR' => 'Fazenda Nova',
                    'fr' => 'Nouvelle Ferme',
                    'de' => 'Neuer Bauernhof',
                    'ru' => 'Новая ферма',
                    'id' => 'Ladang Baru',
                ],
                'aliases' => ['新農場', '農場', 'New Farmstead', 'Farmstead'],
                'security_level' => 'normal',
                'traffic_level' => 'low',
                'environment_type' => 'outdoor_mild',
                'location_kind' => Location::KIND_LANDMARK,
                'building_size' => 'medium',
                'construction_start_star_timestamp' => $tsBuiltFarm - (2 * self::SEASON_MINUTES),
                'built_at_star_timestamp' => $tsBuiltFarm,
                'map_icon' => '🌾',
                'center_x' => -1400,
                'center_y' => 600,
                'center_z' => 0,
                'min_x' => -1550,
                'max_x' => -1250,
                'min_y' => 450,
                'max_y' => 750,
                'min_z' => 0,
                'max_z' => 15,
                'chunk_x' => -2,
                'chunk_y' => 0,
                'default_status' => 'intact',
                'visual_seed' => 305505,
                'visual_seed_prompt' => 'wide establishing photograph of a rustic medieval countryside farmstead, weathered timber barn, dry-stone fence, golden wheat fields',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
            [
                'id' => 'loc-blacksmith-forge',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-port',
                'canonical_name' => 'Blacksmith Forge',
                'name' => '鐵匠鋪',
                'subtitle' => '港邊街區',
                'subtitle_translations' => [
                    'en' => 'Harbor Street',
                    'zh-TW' => '港邊街區',
                    'zh-CN' => '港边街区',
                    'ja' => '港通り',
                    'ko' => '항구 거리',
                ],
                'translations' => [
                    'en' => 'Blacksmith Forge',
                    'zh-TW' => '鐵匠鋪',
                    'zh-CN' => '铁匠铺',
                    'ja' => '鍛冶屋',
                    'ko' => '대장간',
                    'es' => 'Herrería',
                    'pt-BR' => 'Forja do Ferreiro',
                    'fr' => 'Forge du Forgeron',
                    'de' => 'Schmiede',
                    'ru' => 'Кузница',
                    'id' => 'Pandai Besi',
                ],
                'aliases' => ['鐵匠鋪', '鐵匠舖', '打鐵鋪', 'Blacksmith Forge', 'Forge'],
                'security_level' => 'safe',
                'traffic_level' => 'medium',
                'environment_type' => 'indoor',
                'location_kind' => Location::KIND_INDOOR_FLOOR,
                'building_size' => 'small',
                'construction_start_star_timestamp' => $tsBuiltForge - self::SEASON_MINUTES,
                'built_at_star_timestamp' => $tsBuiltForge,
                'map_icon' => '⚒️',
                'center_x' => 120,
                'center_y' => -40,
                'center_z' => 0,
                'min_x' => 110,
                'max_x' => 130,
                'min_y' => -50,
                'max_y' => -30,
                'min_z' => 0,
                'max_z' => 5,
                'chunk_x' => 0,
                'chunk_y' => -1,
                'default_status' => 'intact',
                'visual_seed' => 306606,
                'visual_seed_prompt' => 'wide establishing photograph of a medieval stone blacksmith forge, glowing charcoal hearth, heavy iron anvil, hanging tongs and hammers',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
        ];

        foreach ($locations as $loc) {
            $payload = [
                'world_id' => $loc['world_id'],
                'region_id' => $loc['region_id'],
                'canonical_name' => $loc['canonical_name'],
                'name' => $loc['name'],
                'translations' => json_encode($loc['translations'], JSON_UNESCAPED_UNICODE),
                'aliases' => json_encode($loc['aliases'], JSON_UNESCAPED_UNICODE),
                'security_level' => $loc['security_level'],
                'traffic_level' => $loc['traffic_level'],
                'environment_type' => $loc['environment_type'],
                'default_status' => $loc['default_status'],
                'visual_seed' => $loc['visual_seed'],
                'visual_seed_prompt' => $loc['visual_seed_prompt'],
                'is_dynamic' => $loc['is_dynamic'],
                'created_star_timestamp' => $loc['created_star_timestamp'],
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($hasSpatialCols) {
                $payload = array_merge($payload, [
                    'subtitle' => $loc['subtitle'],
                    'subtitle_translations' => json_encode($loc['subtitle_translations'], JSON_UNESCAPED_UNICODE),
                    'location_kind' => $loc['location_kind'],
                    'building_size' => $loc['building_size'],
                    'construction_start_star_timestamp' => $loc['construction_start_star_timestamp'],
                    'built_at_star_timestamp' => $loc['built_at_star_timestamp'],
                    'map_icon' => $loc['map_icon'],
                    'center_x' => $loc['center_x'],
                    'center_y' => $loc['center_y'],
                    'center_z' => $loc['center_z'],
                    'min_x' => $loc['min_x'],
                    'max_x' => $loc['max_x'],
                    'min_y' => $loc['min_y'],
                    'max_y' => $loc['max_y'],
                    'min_z' => $loc['min_z'],
                    'max_z' => $loc['max_z'],
                    'chunk_x' => $loc['chunk_x'],
                    'chunk_y' => $loc['chunk_y'],
                ]);
            }

            DB::table('locations')->updateOrInsert(
                ['id' => $loc['id']],
                $payload
            );
        }

        if ($hasSpatialCols) {
            $this->seedInitialBuildingEras($now, $locations);
        }

        // Backfill acquired world_entity_states for trackable items seeded before migration 000017.
        (new EconomySeeder)->backfillMissingAcquiredStates($now);

        // Seed baseline NPC location-time presence timeline entries for initial world residents.
        $this->seedInitialNpcTimeline($now);
    }

    /**
     * Seed Era 1 business tenancy entries (location_tenancy) for built structures.
     *
     * @param  list<array<string, mixed>>  $locations
     */
    private function seedInitialBuildingEras(mixed $now, array $locations): void
    {
        if (! Schema::hasTable('world_entity_states')) {
            return;
        }

        $businessTypes = [
            'loc-harbor-tavern' => 'tavern',
            'loc-blacksmith-forge' => 'blacksmith',
            'loc-new-farmstead' => 'farmstead',
            'loc-royal-magic-tower' => 'magic_tower',
        ];

        $eraIds = [
            'loc-harbor-tavern' => '01JFERAINIT000000000000001',
            'loc-blacksmith-forge' => '01JFERAINIT000000000000002',
            'loc-new-farmstead' => '01JFERAINIT000000000000003',
            'loc-royal-magic-tower' => '01JFERAINIT000000000000004',
        ];

        foreach ($locations as $loc) {
            $id = (string) $loc['id'];
            if (! isset($businessTypes[$id])) {
                continue;
            }
            $builtTs = (int) $loc['built_at_star_timestamp'];
            $starTime = StarCalendar::fromTimestamp($builtTs);

            $exists = DB::table('world_entity_states')
                ->where('world_id', World::DEFAULT_WORLD_ID)
                ->where('entity_type', WorldEntityState::ENTITY_LOCATION_TENANCY)
                ->where('entity_id', $id)
                ->exists();
            if ($exists) {
                continue;
            }

            DB::table('world_entity_states')->insert([
                'id' => $eraIds[$id],
                'world_id' => World::DEFAULT_WORLD_ID,
                'entity_type' => WorldEntityState::ENTITY_LOCATION_TENANCY,
                'entity_id' => $id,
                'status' => 'active',
                'prerequisite_status' => 'intact',
                'state_payload' => json_encode([
                    'business_type' => $businessTypes[$id],
                    'name' => $loc['name'],
                    'canonical_name' => $loc['canonical_name'],
                    'translations' => $loc['translations'],
                    'map_icon' => $loc['map_icon'],
                    'environment_type' => $loc['environment_type'],
                    'prep_days' => 0,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'summary_en' => sprintf('%s opened for business.', $loc['canonical_name']),
                'summary_original' => sprintf('%s 正式啟用營業。', $loc['name']),
                'summary_translations' => json_encode([
                    'en' => sprintf('%s opened for business.', $loc['canonical_name']),
                    'zh-TW' => sprintf('%s 正式啟用營業。', $loc['name']),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'source_locale' => 'zh-TW',
                'is_major_event' => false,
                'effective_star_time' => json_encode($starTime),
                'effective_star_timestamp' => $builtTs,
                'created_at' => $now,
            ]);
        }
    }

    public function seedInitialNpcTimeline($now = null): void
    {
        if (! Schema::hasTable('world_entity_states')) {
            return;
        }
        $now ??= now('UTC');
        // Irene (born 1066) anchors at Harbor Tavern once adult (1084);
        // Raine (born 1058) begins resting at Harbor Tavern from Star Year 1098.
        $ts1084 = StarCalendar::toTimestamp(['year' => 1084, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]);
        $ts1098 = StarCalendar::toTimestamp(['year' => 1098, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 0]);

        $residents = [
            [
                'id' => '01JFNPCINIT000000000000001',
                'entity_id' => 'npc-innkeeper',
                'location_id' => 'loc-harbor-tavern',
                'location' => '港邊酒館',
                'presence_status' => 'anchored',
                'effective_star_time' => ['year' => 1084, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
                'effective_star_timestamp' => $ts1084,
                'summary_en' => 'Innkeeper · Irene tends the bar at Harbor Tavern.',
                'summary_original' => '老闆娘・艾琳在港邊酒館內照料吧台。',
            ],
            [
                'id' => '01JFNPCINIT000000000000002',
                'entity_id' => 'npc-knight',
                'location_id' => 'loc-harbor-tavern',
                'location' => '港邊酒館',
                'presence_status' => 'anchored',
                'effective_star_time' => ['year' => 1098, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 0],
                'effective_star_timestamp' => $ts1098,
                'summary_en' => 'Wandering Blade · Raine rests quietly at a corner table in Harbor Tavern.',
                'summary_original' => '流浪劍士・雷恩在港邊酒館角落靜靜休憩。',
            ],
        ];

        foreach ($residents as $res) {
            $existingSeed = DB::table('world_entity_states')
                ->where('id', $res['id'])
                ->first();
            if ($existingSeed !== null) {
                if ((int) $existingSeed->effective_star_timestamp === 0) {
                    DB::table('world_entity_states')
                        ->where('id', $res['id'])
                        ->update([
                            'effective_star_time' => json_encode($res['effective_star_time']),
                            'effective_star_timestamp' => $res['effective_star_timestamp'],
                        ]);
                }

                continue;
            }

            $exists = DB::table('world_entity_states')
                ->where('world_id', World::DEFAULT_WORLD_ID)
                ->where('entity_type', 'npc')
                ->where('entity_id', $res['entity_id'])
                ->exists();
            if ($exists) {
                continue;
            }

            DB::table('world_entity_states')->insert([
                'id' => $res['id'],
                'world_id' => World::DEFAULT_WORLD_ID,
                'entity_type' => 'npc',
                'entity_id' => $res['entity_id'],
                'status' => 'present',
                'prerequisite_status' => 'alive',
                'state_payload' => json_encode([
                    'location_id' => $res['location_id'],
                    'location' => $res['location'],
                    'presence_status' => $res['presence_status'],
                    'companion_character_id' => '',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'summary_en' => $res['summary_en'],
                'summary_original' => $res['summary_original'],
                'summary_translations' => json_encode([
                    'en' => $res['summary_en'],
                    'zh-TW' => $res['summary_original'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'source_locale' => 'zh-TW',
                'is_major_event' => false,
                'effective_star_time' => json_encode($res['effective_star_time']),
                'effective_star_timestamp' => $res['effective_star_timestamp'],
                'created_at' => $now,
            ]);
        }
    }
}
