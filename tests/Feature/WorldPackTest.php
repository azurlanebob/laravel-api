<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Services\WorldPackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class WorldPackTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_seeds_world_medieval_and_backfills_world_id_across_core_tables(): void
    {
        $expectedTables = [
            'rooms',
            'npcs',
            'room_npcs',
            'player_characters',
            'chat_messages',
            'npc_character_knowledge',
            'actor_avatars',
            'calendars',
            'regions',
        ];

        foreach ($expectedTables as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'world_id'), "Expected world_id column on {$table}");
        }

        $world = DB::table('worlds')->where('id', 'world_medieval')->first();
        $this->assertNotNull($world);
        $this->assertSame('Taleweaving（中世紀劍與魔法）', $world->name);
        $this->assertSame('Taleweaving', $world->display_name);
        $this->assertSame('taleweaving', $world->slug);
        $this->assertStringContainsString('Taleweaving', (string) $world->localization_tone_prompt);
        $this->assertSame(1, (int) $world->is_active);

        $visual = json_decode((string) $world->visual_pipeline, true);
        $this->assertStringContainsString('realistic medieval photography', strtolower((string) ($visual['base_positive'] ?? '')));
        $this->assertStringNotContainsString('painterly oil', strtolower((string) ($visual['base_positive'] ?? '')));

        $innkeeper = DB::table('npcs')->where('id', 'npc-innkeeper')->first();
        $this->assertNotNull($innkeeper);
        $this->assertSame('world_medieval', $innkeeper->world_id);
        $this->assertStringContainsString('realistic medieval photograph', strtolower((string) $innkeeper->appearance_seed_prompt));
        $this->assertStringNotContainsString('painterly oil', strtolower((string) $innkeeper->appearance_seed_prompt));

        $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
        $this->assertNotNull($knight);
        $profile = json_decode((string) $knight->personality_profile, true);
        foreach (['courage', 'suspicion', 'proactivity', 'altruism', 'extroversion', 'directness', 'integrity'] as $dim) {
            $this->assertArrayHasKey($dim, $profile);
        }
        $this->assertNotEmpty((string) ($knight->current_activity ?? ''));
        $this->assertNotEmpty((string) ($knight->activity_state ?? ''));

        $this->assertTrue(Schema::hasColumns('npcs', ['current_activity', 'activity_state', 'companion_tier', 'companion_purpose']));
        $this->assertTrue(Schema::hasColumns('npc_player_relationships', [
            'target_type',
            'trust',
            'evaluation_summary',
            'short_term_agenda',
            'pending_hook',
            'pending_debt',
            'pending_debt_currency_id',
        ]));

        // Verify world_medieval occupation_baselines include 7th dimension integrity
        $baselines = json_decode((string) $world->occupation_baselines, true);
        $this->assertArrayHasKey('integrity', $baselines['innkeeper']['dimensions']);
        $this->assertArrayHasKey('integrity', $baselines['thief']['dimensions']);
    }

    public function test_public_world_endpoints_omit_internal_prompts_and_guardrails(): void
    {
        $listRes = $this->getJson('/v1/worlds')->assertOk();
        $listRes->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'world_medieval')
            ->assertJsonPath('data.0.visual_style', 'Realistic Medieval Photography');

        $showRes = $this->getJson('/v1/worlds/world_medieval')->assertOk();
        $showRes->assertJsonPath('data.id', 'world_medieval')
            ->assertJsonPath('data.races.0.label', '人類')
            ->assertJsonPath('data.starting_character_policy.allow_unlimited_starting_wealth', true);

        $data = $showRes->json('data');
        $this->assertArrayNotHasKey('genre_rules', $data);
        $this->assertArrayNotHasKey('occupation_baselines', $data);
        $this->assertArrayNotHasKey('visual_pipeline', $data);
        $this->assertArrayNotHasKey('localization_tone_prompt', $data);
        $this->assertArrayNotHasKey('visual_prompt_en', $data['races'][0]);

        $this->getJson('/v1/worlds/non_existent_world')->assertStatus(404);
    }

    public function test_internal_worldpack_api_requires_token_and_invalidates_cache_on_upsert(): void
    {
        config(['services.internal.token' => 'secret-internal-token-123']);

        // Unauthorized without token
        $this->getJson('/v1/internal/worlds/world_medieval')->assertStatus(403);
        $this->putJson('/v1/internal/worlds/world_scifi', [])->assertStatus(403);

        $headers = ['X-Internal-Token' => 'secret-internal-token-123'];

        // Authorized internal GET returns full WorldPack including guardrails & visual_pipeline
        $internalGet = $this->getJson('/v1/internal/worlds/world_medieval', $headers)->assertOk();
        $internalGet->assertJsonPath('data.id', 'world_medieval')
            ->assertJsonStructure([
                'data' => [
                    'genre_rules' => ['world_prompt', 'forbidden_concepts', 'causality_intervention_style'],
                    'occupation_baselines',
                    'visual_pipeline' => ['workflow_template', 'base_positive', 'base_negative'],
                ],
            ]);

        // Pre-warm cache then upsert via internal API -> cache must update immediately
        $svc = app(WorldPackService::class);
        $this->assertNotNull($svc->getInternalWorldPack('world_medieval'));
        $this->assertTrue(Cache::has('worldpack:world_medieval'));

        $scifiPayload = $this->scifiWorldPackPayload();
        $this->putJson('/v1/internal/worlds/world_scifi', $scifiPayload, $headers)
            ->assertOk()
            ->assertJsonPath('data.id', 'world_scifi')
            ->assertJsonPath('data.genre', 'sci_fi');

        $cachedScifi = Cache::get('worldpack:world_scifi');
        $this->assertIsArray($cachedScifi);
        $this->assertSame('Starship Odyssey', $cachedScifi['display_name']);
    }

    public function test_world_id_isolates_characters_activation_and_whitelists_between_worlds(): void
    {
        config(['services.internal.token' => 'secret-internal-token-123']);
        $headers = ['X-User-Sub' => 'multi-world-user', 'X-User-Name' => 'Pilot'];

        // Seed second sci-fi WorldPack via internal API
        $this->putJson('/v1/internal/worlds/world_scifi', $this->scifiWorldPackPayload(), [
            'X-Internal-Token' => 'secret-internal-token-123',
        ])->assertOk();

        // 1. Medieval world auto-provisions medieval starter
        $medList = $this->getJson('/v1/characters?world_id=world_medieval', $headers)->assertOk();
        $medCharId = (string) $medList->json('data.0.id');
        $this->assertSame('world_medieval', $medList->json('data.0.world_id'));
        $this->assertSame('無名旅人', $medList->json('data.0.name'));

        // 2. Sci-fi world auto-provisions sci-fi starter independently (does NOT deactivate medieval character!)
        $scifiList = $this->getJson('/v1/characters?world_id=world_scifi', $headers)->assertOk();
        $scifiStarterId = (string) $scifiList->json('data.0.id');
        $this->assertNotSame($medCharId, $scifiStarterId);
        $this->assertSame('world_scifi', $scifiList->json('data.0.world_id'));
        $this->assertSame('無名艦員', $scifiList->json('data.0.name'));
        $this->assertSame('人類', $scifiList->json('data.0.visibility_profile.race'));

        // Medieval character must still be active in world_medieval
        $medRecheck = $this->getJson('/v1/characters?world_id=world_medieval', $headers)->assertOk();
        $this->assertTrue((bool) $medRecheck->json('data.0.is_active'));
        $this->assertSame($medCharId, $medRecheck->json('active_character_id'));

        // 3. Sci-fi character creation accepts sci-fi race & gear, rejects medieval-only gear
        $this->postJson('/v1/characters', [
            'world_id' => 'world_scifi',
            'age' => 120,
            'starting_star_time' => ['year' => 3100, 'month' => 4, 'day' => 10, 'hour' => 9, 'minute' => 0],
            'visibility_profile' => [
                'race' => '合成人',
                'visible_equipment' => ['木製旅杖'],
            ],
        ], $headers)->assertStatus(422);

        $createdScifi = $this->postJson('/v1/characters', [
            'world_id' => 'world_scifi',
            'age' => 120,
            'starting_star_time' => ['year' => 3100, 'month' => 4, 'day' => 10, 'hour' => 9, 'minute' => 0],
            'visibility_profile' => [
                'race' => '合成人',
                'gender' => '中性',
                'body_type' => '修長',
                'appearance_template' => 'bridge_officer',
                'visible_equipment' => ['標準艦員識別牌'],
            ],
        ], $headers)->assertCreated();

        $createdScifi->assertJsonPath('data.world_id', 'world_scifi')
            ->assertJsonPath('data.name', '無名艦員')
            ->assertJsonPath('data.visibility_profile.race', '合成人')
            ->assertJsonPath('data.visibility_profile.visible_equipment.0.value', '標準艦員識別牌');

        // 4. Calendar endpoint respects world_id
        $this->getJson('/v1/calendars?world_id=world_scifi')
            ->assertOk()
            ->assertJsonPath('world_id', 'world_scifi')
            ->assertJsonPath('calendars.0.id', 'galactic');
    }

    public function test_star_calendar_formatting_never_leaks_negative_years(): void
    {
        $this->assertSame('奧瑞恩建國前 100 年', StarCalendar::formatLocalYear(900, -1000, '奧瑞恩曆'));
        $this->assertSame('奧瑞恩建國元年', StarCalendar::formatLocalYear(1000, -1000, '奧瑞恩曆'));
        $this->assertSame('奧瑞恩曆 100 年', StarCalendar::formatLocalYear(1100, -1000, '奧瑞恩曆'));

        $this->assertSame('星歷前 400 年', StarCalendar::formatCanonicalYear(-400));
        $this->assertSame('星歷元年', StarCalendar::formatCanonicalYear(0));

        $display = StarCalendar::formatDisplay(
            ['year' => 900, 'month' => 3, 'day' => 15, 'hour' => 18, 'minute' => 30],
            -1000,
            '奧瑞恩曆',
        );
        $this->assertStringContainsString('奧瑞恩建國前 100 年', $display);
        $this->assertStringNotContainsString('-100', $display);
    }

    /**
     * @return array<string, mixed>
     */
    private function scifiWorldPackPayload(): array
    {
        return [
            'name' => '星際遠征：奧德賽號',
            'display_name' => 'Starship Odyssey',
            'slug' => 'starship-odyssey',
            'genre' => 'sci_fi',
            'description' => '跨星系艦橋多 NPC 科幻敘事世界',
            'is_active' => true,
            'default_locale' => 'en',
            'localization_tone_prompt' => 'for the sci-fi starship RPG "Starship Odyssey". Preserve technical sci-fi tone naturally.',
            'default_actor_label' => '無名艦員',
            'default_actor_label_en' => 'Unnamed Crewmember',
            'default_origin_label' => '見習艦員',
            'default_origin_label_en' => 'Ensign',
            'default_room_id' => 'bridge-1',
            'genre_rules' => [
                'world_prompt' => '星際遠征科幻世界：艦隊在深空探索未知星域。',
                'forbidden_concepts' => ['魔法杖', '火球術', '龍息'],
                'causality_intervention_style' => '曲速核心安全鎖死、AI 中樞覆寫阻擋',
            ],
            'calendar_config' => [
                'canonical_id' => 'galactic',
                'canonical_name' => '星際標準曆',
                'canonical_era_label' => '銀河曆',
                'default_start_time' => ['year' => 3100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
                'eras' => [
                    ['id' => 'galactic', 'name' => '星際標準曆', 'era_label' => '銀河曆', 'year_offset' => 0, 'is_canonical' => true],
                ],
            ],
            'races' => [
                ['key' => 'human', 'label' => '人類', 'public_description' => '地球聯邦後裔', 'visual_prompt_en' => 'human'],
                ['key' => 'synth', 'label' => '合成人', 'public_description' => '具微弱光學脈絡的人造人', 'visual_prompt_en' => 'android with subtle optic circuitry'],
            ],
            'occupation_baselines' => [
                'commander' => ['key' => 'commander', 'label' => '艦長', 'dimensions' => ['courage' => [70, 95], 'suspicion' => [45, 75], 'proactivity' => [65, 95], 'altruism' => [50, 85], 'extroversion' => [50, 80], 'directness' => [65, 95]]],
            ],
            'starting_character_policy' => [
                'allow_unlimited_starting_wealth' => true,
                'max_starting_equipment_tier' => 1,
                'max_starting_traits' => 2,
                'default_age' => 26,
                'default_appearance_template' => 'bridge_officer',
                'appearance_templates' => [
                    ['key' => 'bridge_officer', 'label' => '整潔的艦隊勤務服'],
                ],
                'genders' => [
                    ['key' => 'unspecified', 'label' => '未指定'],
                    ['key' => 'neutral', 'label' => '中性'],
                ],
                'body_types' => [
                    ['key' => 'average', 'label' => '一般體型'],
                    ['key' => 'slender', 'label' => '修長'],
                ],
                'visible_equipment_whitelist' => [
                    ['key' => 'crew_badge', 'label' => '標準艦員識別牌', 'tier' => 1],
                ],
            ],
            'visual_pipeline' => [
                'workflow_template' => 'cinematic_scifi_photography_sdxl',
                'style_label' => 'Cinematic Sci-Fi Photography',
                'base_positive' => 'cinematic sci-fi photography portrait, starship bridge ambient lighting, upper body portrait',
                'base_negative' => 'medieval armor, oil painting, blurry, watermark, text',
            ],
        ];
    }

    public function test_creature_races_are_seeded_and_excluded_from_player_character_creation(): void
    {
        foreach (['entity_kind', 'can_speak', 'active_time_slots', 'active_until_star_timestamp'] as $col) {
            $this->assertTrue(Schema::hasColumn('npcs', $col), "Expected {$col} column on npcs");
        }

        $showRes = $this->getJson('/v1/worlds/world_medieval')->assertOk();
        $races = $showRes->json('data.races');
        $byKey = collect($races)->keyBy('key');

        $this->assertTrue((bool) ($byKey->get('human')['playable'] ?? false));
        $this->assertSame('sentient', $byKey->get('human')['entity_kind'] ?? null);

        foreach (['beast' => '野獸', 'dog' => '狗', 'horse' => '馬'] as $key => $label) {
            $entry = $byKey->get($key);
            $this->assertNotNull($entry, "Expected creature race {$key} in world_medieval");
            $this->assertSame($label, $entry['label']);
            $this->assertFalse((bool) ($entry['playable'] ?? true));
            $this->assertSame('creature', $entry['entity_kind'] ?? null);
        }

        $policy = app(\App\Modules\PlayerIdentity\Services\PlayerCharacterService::class)
            ->resolveCreationPolicy('world_medieval');
        $this->assertContains('人類', $policy['races']);
        $this->assertContains('精靈', $policy['races']);
        $this->assertNotContains('狗', $policy['races']);
        $this->assertNotContains('馬', $policy['races']);
        $this->assertNotContains('野獸', $policy['races']);

        $headers = ['X-User-Sub' => 'creature-guard-user', 'X-User-Name' => 'Tester'];
        $this->postJson('/v1/characters', [
            'world_id' => 'world_medieval',
            'age' => 22,
            'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
            'visibility_profile' => [
                'race' => '狗',
                'body_type' => '一般體型',
                'appearance_template' => 'ordinary',
            ],
        ], $headers)->assertStatus(422);
    }

    public function test_rename_migration_updates_legacy_storing_world_medieval_fields(): void
    {
        $genreRules = json_decode((string) DB::table('worlds')->where('id', 'world_medieval')->value('genre_rules'), true);
        $genreRules['world_prompt'] = '中世紀劍與魔法奇幻世界「Storing」：測試保留自訂提示。';

        DB::table('worlds')->where('id', 'world_medieval')->update([
            'name' => 'Storing（中世紀劍與魔法）',
            'display_name' => 'Storing',
            'slug' => 'storing',
            'localization_tone_prompt' => 'for the medieval sword-and-magic RPG "Storing". Preserve character tone, fantasy terminology, proper nouns, and punctuation naturally.',
            'genre_rules' => json_encode($genreRules, JSON_UNESCAPED_UNICODE),
        ]);

        Cache::put('worldpack:world_medieval', ['display_name' => 'Storing'], 60);

        $migration = require database_path('migrations/2026_12_29_000030_rename_world_medieval_to_taleweaving.php');
        $migration->up();

        $updated = DB::table('worlds')->where('id', 'world_medieval')->first();
        $this->assertNotNull($updated);
        $this->assertSame('Taleweaving（中世紀劍與魔法）', $updated->name);
        $this->assertSame('Taleweaving', $updated->display_name);
        $this->assertSame('taleweaving', $updated->slug);
        $this->assertStringContainsString('"Taleweaving"', (string) $updated->localization_tone_prompt);
        $this->assertStringNotContainsString('Storing', (string) $updated->localization_tone_prompt);

        $updatedRules = json_decode((string) $updated->genre_rules, true);
        $this->assertSame('中世紀劍與魔法奇幻世界「Taleweaving」：測試保留自訂提示。', $updatedRules['world_prompt'] ?? null);
        $this->assertFalse(Cache::has('worldpack:world_medieval'));
    }
}
