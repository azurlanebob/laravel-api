<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Contracts\CreationParserClientInterface;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Modules\PlayerIdentity\Support\RaceAttributeCalculator;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use Database\Seeders\WorldPackSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RaceAttributesAndAppearanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_and_worldpack_seed_populate_race_ranges_and_dragonborn_tail(): void
    {
        $this->seed(WorldPackSeeder::class);

        $world = World::query()->findOrFail(World::DEFAULT_WORLD_ID);
        $races = collect($world->races);

        $dragonborn = $races->firstWhere('key', 'dragonborn');
        $this->assertNotNull($dragonborn);
        $this->assertArrayHasKey('height_range_cm', $dragonborn);
        $this->assertArrayHasKey('weight_range_kg', $dragonborn);
        $this->assertArrayHasKey('attribute_ranges', $dragonborn);
        $this->assertStringContainsString('tail', strtolower((string) ($dragonborn['mandatory_visual_traits_en'] ?? '')));

        $public = $world->toPublicArray();
        $publicJson = json_encode($public, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($publicJson);
        $this->assertStringNotContainsString('height_range_cm', $publicJson);
        $this->assertStringNotContainsString('attribute_ranges', $publicJson);
        $this->assertArrayHasKey('adult_age', $public['races'][0]);

        $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
        if ($knight !== null) {
            $this->assertNotNull($knight->adult_height_cm);
            $this->assertNotNull($knight->base_attributes);
            $this->assertStringNotContainsString('short brown hair', strtolower((string) ($knight->appearance_seed_prompt ?? '')));
        }
    }

    public function test_growth_curve_and_three_layer_attribute_aggregation(): void
    {
        $this->assertSame(25, RaceAttributeCalculator::adultAge(300));
        $this->assertSame(20, RaceAttributeCalculator::adultAge(100));
        $this->assertSame(3, RaceAttributeCalculator::adultAge(15));

        $birth = 1000 * StarCalendar::MINUTES_PER_YEAR;
        $infant = RaceAttributeCalculator::effectivePhysicalAt(180, 75, $birth, $birth, 100);
        $child = RaceAttributeCalculator::effectivePhysicalAt(180, 75, $birth, $birth + 10 * StarCalendar::MINUTES_PER_YEAR, 100);
        $adult = RaceAttributeCalculator::effectivePhysicalAt(180, 75, $birth, $birth + 20 * StarCalendar::MINUTES_PER_YEAR, 100);

        $this->assertLessThan($child['height_cm'], $infant['height_cm']);
        $this->assertSame(180, $adult['height_cm']);
        $this->assertSame(75, $adult['weight_kg']);

        $nowT = 1100 * StarCalendar::MINUTES_PER_YEAR;
        $agg = RaceAttributeCalculator::aggregateEffectiveAttributes(
            ['strength' => 80, 'constitution' => 60, 'agility' => 50, 'magic' => 95],
            [
                ['effective_star_timestamp' => $nowT - 10, 'state_payload' => ['strength_delta' => 40, 'magic_delta' => 19]],
                ['effective_star_timestamp' => $nowT + 1000, 'state_payload' => ['agility_delta' => 10]],
            ],
            [
                ['effective_star_timestamp' => $nowT - 5, 'state_payload' => ['magic_bonus' => 15, 'is_permanent' => true, 'source_label' => '星輝祝聖']],
            ],
            $nowT,
        );

        $this->assertSame(16, $agg['training_deltas']['strength']);
        $this->assertSame(96, $agg['natural']['strength']);
        $this->assertSame(0, $agg['training_deltas']['agility']);
        $this->assertSame(114, $agg['natural']['magic']);
        $this->assertSame(129, $agg['effective']['magic']);
        $this->assertSame(['星輝祝聖'], $agg['active_external_labels']);
    }

    public function test_custom_race_balance_lock_and_zero_number_character_api_contract(): void
    {
        $this->seed(WorldPackSeeder::class);

        $locked = RaceAttributeCalculator::enforceCustomRaceBalance([
            'key' => 'titan_kin',
            'label' => '泰坦遺裔',
            'attribute_ranges' => [
                'strength' => [90, 115],
                'constitution' => [85, 95],
                'agility' => [75, 95],
                'magic' => [80, 95],
            ],
        ]);

        $medianSum = 0.0;
        $hasWeakness = false;
        foreach ($locked['attribute_ranges'] as [$lo, $hi]) {
            $this->assertLessThanOrEqual(95, $hi);
            $mid = ($lo + $hi) / 2.0;
            $medianSum += $mid;
            if ($mid <= 45.0) {
                $hasWeakness = true;
            }
        }
        $this->assertLessThanOrEqual(220.0, $medianSum);
        $this->assertTrue($hasWeakness);

        $this->app->instance(CreationParserClientInterface::class, new class implements CreationParserClientInterface
        {
            public function parseCreation(array $payload): array
            {
                return [
                    'status' => 'ok',
                    'character_name' => '凱爾',
                    'race' => '人類',
                    'gender' => '男性',
                    'body_type' => '高大結實',
                    'appearance_summary' => '眼角帶疤的褐髮傭兵',
                    'origin_label' => '邊境傭兵',
                    'equipped_items' => [],
                    'carried_items' => [],
                    'wallet_copper' => 25,
                    'gold_bars' => 0,
                    'traits' => [],
                    'attribute_hints' => ['strength' => 'high', 'magic' => 'low'],
                    'appearance_profile' => [
                        'skin_tone_code' => 'tone_04',
                        'custom_traits_en' => ['weathered sun-tanned knuckles'],
                    ],
                    'mutable_appearance' => [
                        'hair_color' => 'dark_brown',
                        'hair_length' => 'short',
                        'scars' => ['diagonal scar across left eyebrow'],
                    ],
                ];
            }
        });

        $headers = ['X-User-Sub' => 'bob39-user-1', 'X-User-Name' => 'Tester'];
        $previewRes = $this->postJson('/v1/characters/preview', [
            'description' => '一名高大結實、左眉帶疤的邊境人類傭兵',
            'locale' => 'zh-TW',
        ], $headers)->assertOk();

        $previewRes->assertJsonStructure([
            'data' => [
                'preview_token',
                'narrative_attributes' => [
                    'height_impression',
                    'build_impression',
                    'attribute_tiers' => ['strength', 'constitution', 'agility', 'magic'],
                ],
            ],
        ]);
        $previewJson = json_encode($previewRes->json('data'), JSON_UNESCAPED_UNICODE);
        $this->assertIsString($previewJson);
        $this->assertStringNotContainsString('adult_height_cm', $previewJson);
        $this->assertStringNotContainsString('base_attributes', $previewJson);

        $createRes = $this->postJson('/v1/characters', [
            'preview_token' => $previewRes->json('data.preview_token'),
            'age' => 26,
            'starting_star_time' => ['year' => 1100, 'month' => 3, 'day' => 10, 'hour' => 9, 'minute' => 0],
            'locale' => 'zh-TW',
        ], $headers)->assertCreated();

        $charId = (string) $createRes->json('data.id');
        /** @var PlayerCharacter $charModel */
        $charModel = PlayerCharacter::query()->findOrFail($charId);
        $this->assertNotNull($charModel->adult_height_cm);
        $this->assertNotNull($charModel->base_attributes);
        $this->assertSame('tone_04', $charModel->appearance_profile['skin_tone_code'] ?? null);

        $state = DB::table('world_entity_states')
            ->where('entity_type', 'actor_appearance_state')
            ->where('entity_id', $charId)
            ->first();
        $this->assertNotNull($state);

        $listRes = $this->getJson('/v1/characters', $headers)->assertOk();
        $listJson = json_encode($listRes->json('data.0.narrative_attributes'), JSON_UNESCAPED_UNICODE);
        $this->assertIsString($listJson);
        $this->assertStringContainsString('attribute_tiers', $listJson);
        $this->assertDoesNotMatchRegularExpression('/\b(cm|kg)\b/i', $listJson);
    }

    public function test_cleanup_migration_removes_rounded_human_ears_from_world_npcs_and_characters(): void
    {
        $this->seed(WorldPackSeeder::class);

        $world = World::query()->findOrFail(World::DEFAULT_WORLD_ID);
        $races = $world->races;
        foreach ($races as $idx => $race) {
            if (($race['key'] ?? '') === 'human') {
                $races[$idx]['mandatory_visual_traits_en'] = 'human proportions, rounded human ears';
            }
        }
        $races[] = ['key' => 'custom_test_kin', 'label' => '測試異族', 'mandatory_visual_traits_en' => 'glowing sigils'];
        $world->races = $races;
        $world->save();

        DB::table('npcs')->where('id', 'npc-innkeeper')->update([
            'appearance_seed_prompt' => 'realistic medieval photograph portrait of a warm-hearted human female tavern innkeeper, human proportions, rounded human ears, warm amber eyes',
        ]);

        $charId = 'char-ear-cleanup-1';
        DB::table('player_characters')->insert([
            'id' => $charId,
            'user_sub' => 'bob39-cleanup-user',
            'world_id' => World::DEFAULT_WORLD_ID,
            'name' => '梅格',
            'age' => 20,
            'appearance_seed_prompt' => 'raw photo, realistic human woman, human proportions, rounded human ears, sapphire blue eyes',
            'identity_card' => json_encode([]),
            'visibility_profile' => json_encode(['race' => '人類']),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $migration = require database_path('migrations/2026_12_29_000029_cleanup_rounded_human_ears_prompts.php');
        $migration->up();

        $world->refresh();
        $human = collect($world->races)->firstWhere('key', 'human');
        $custom = collect($world->races)->firstWhere('key', 'custom_test_kin');
        $this->assertSame('human proportions', $human['mandatory_visual_traits_en'] ?? null);
        $this->assertNotNull($custom);

        $innkeeperSeed = (string) DB::table('npcs')->where('id', 'npc-innkeeper')->value('appearance_seed_prompt');
        $this->assertStringNotContainsString('rounded human ears', strtolower($innkeeperSeed));
        $this->assertStringContainsString('human proportions', strtolower($innkeeperSeed));

        $charSeed = (string) DB::table('player_characters')->where('id', $charId)->value('appearance_seed_prompt');
        $this->assertStringNotContainsString('rounded human ears', strtolower($charSeed));
        $this->assertStringContainsString('sapphire blue eyes', strtolower($charSeed));
    }
}
