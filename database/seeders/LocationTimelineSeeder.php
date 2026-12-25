<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\World\Models\World;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LocationTimelineSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('locations')) {
            return;
        }

        $now = now('UTC');
        $locations = [
            [
                'id' => 'loc-harbor-tavern',
                'world_id' => World::DEFAULT_WORLD_ID,
                'region_id' => 'region-port',
                'canonical_name' => 'Harbor Tavern',
                'name' => '港邊酒館',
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
                'default_status' => 'intact',
                'visual_seed' => 306606,
                'visual_seed_prompt' => 'wide establishing photograph of a medieval stone blacksmith forge, glowing charcoal hearth, heavy iron anvil, hanging tongs and hammers',
                'is_dynamic' => false,
                'created_star_timestamp' => 0,
            ],
        ];

        foreach ($locations as $loc) {
            DB::table('locations')->updateOrInsert(
                ['id' => $loc['id']],
                [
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
                ]
            );
        }

        // Backfill acquired world_entity_states for trackable items seeded before migration 000017.
        (new EconomySeeder)->backfillMissingAcquiredStates($now);

        // Seed baseline NPC location-time presence timeline entries for initial world residents.
        $this->seedInitialNpcTimeline($now);
    }

    public function seedInitialNpcTimeline($now = null): void
    {
        if (! Schema::hasTable('world_entity_states')) {
            return;
        }
        $now ??= now('UTC');
        $residents = [
            [
                'id' => '01JFNPCINIT000000000000001',
                'entity_id' => 'npc-innkeeper',
                'location_id' => 'loc-harbor-tavern',
                'location' => '港邊酒館',
                'presence_status' => 'anchored',
                'summary_en' => 'Innkeeper · Irene tends the bar at Harbor Tavern.',
                'summary_original' => '老闆娘・艾琳在港邊酒館內照料吧台。',
            ],
            [
                'id' => '01JFNPCINIT000000000000002',
                'entity_id' => 'npc-knight',
                'location_id' => 'loc-harbor-tavern',
                'location' => '港邊酒館',
                'presence_status' => 'anchored',
                'summary_en' => 'Wandering Blade · Raine rests quietly at a corner table in Harbor Tavern.',
                'summary_original' => '流浪劍士・雷恩在港邊酒館角落靜靜休憩。',
            ],
        ];

        foreach ($residents as $res) {
            $exists = DB::table('world_entity_states')
                ->where('world_id', World::DEFAULT_WORLD_ID)
                ->where('entity_type', 'npc')
                ->where('entity_id', $res['entity_id'])
                ->where('effective_star_timestamp', 0)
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
                'effective_star_time' => json_encode(['year' => 0, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]),
                'effective_star_timestamp' => 0,
                'created_at' => $now,
            ]);
        }
    }
}
