<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Contracts\CreationParserClientInterface;
use App\Modules\PlayerIdentity\Exceptions\CreationParserUnavailableException;
use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\World\Models\World;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdvancedCharacterCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_rejects_out_of_world_concepts_and_returns_503_when_llm_unavailable(): void
    {
        $headers = ['X-User-Sub' => 'adv-user-1', 'X-User-Name' => 'Test'];

        // 1. Out-of-world concept rejected by Layer 1 WorldPack guard before LLM
        $this->postJson('/v1/characters/preview', [
            'description' => '我是一名拿著雷射槍的賽博龐克駭客',
            'locale' => 'zh-TW',
        ], $headers)->assertStatus(422);

        // 2. When LLM parser chain is unavailable -> 503 LLM_UNAVAILABLE (no degraded rule creation)
        $this->app->instance(CreationParserClientInterface::class, new class implements CreationParserClientInterface
        {
            public function parseCreation(array $payload): array
            {
                throw new CreationParserUnavailableException;
            }
        });

        $this->postJson('/v1/characters/preview', [
            'description' => '我叫亞瑟，是一個拿著舊鐵劍的旅人',
            'locale' => 'zh-TW',
        ], $headers)
            ->assertStatus(503)
            ->assertJsonPath('code', 'LLM_UNAVAILABLE');
    }

    public function test_preview_and_confirm_creation_applies_tier_downgrade_wealth_split_hidden_name_and_custom_race(): void
    {
        $headers = ['X-User-Sub' => 'adv-user-2', 'X-User-Name' => 'Test'];

        $this->app->instance(CreationParserClientInterface::class, new class implements CreationParserClientInterface
        {
            public function parseCreation(array $payload): array
            {
                return [
                    'status' => 'ok',
                    'character_name' => '亞瑟',
                    'race' => '血族',
                    'custom_race' => [
                        'key' => 'vampire_kin',
                        'label' => '血族',
                        'translations' => ['en' => 'Vampire Kin', 'zh-TW' => '血族', 'ja' => '吸血鬼族'],
                        'public_description' => '蒼白優雅、畏光且雙瞳微泛緋紅的夜行異族',
                        'visual_traits' => '膚色蒼白、微露尖齒、暗紅雙瞳',
                        'visual_prompt_en' => 'pale humanoid with crimson eyes',
                    ],
                    'gender' => '男性',
                    'body_type' => '修長',
                    'appearance_notes' => '膚色蒼白、披著深灰長斗篷的男子',
                    'appearance_notes_en' => 'A pale slender man wearing a worn dark-grey traveling cloak',
                    'appearance_translations' => [
                        'en' => 'A pale slender man wearing a worn dark-grey traveling cloak',
                        'zh-TW' => '膚色蒼白、披著深灰長斗篷的男子',
                    ],
                    'origin_label' => '沒落貴族',
                    'origin_note' => '家道中落的遠行者',
                    'equipment' => [
                        [
                            'name' => '破滅神劍',
                            'name_en' => 'Mythic Ruin Blade',
                            'category' => 'weapon',
                            'placement' => 'equipped',
                            'requested_tier' => 5,
                            'downgraded_name' => '略顯陳舊的鐵長劍',
                            'downgraded_name_en' => 'Worn Iron Longsword',
                            'was_downgraded' => true,
                        ],
                        [
                            'name' => '祖傳家徽戒指',
                            'name_en' => 'Heirloom Signet Ring',
                            'category' => 'narrative',
                            'placement' => 'carried',
                            'requested_tier' => 1,
                            'was_downgraded' => false,
                        ],
                    ],
                    'wealth' => [
                        'mentioned' => true,
                        'total_copper' => 2350500, // 2 gold bars (2,000,000) + 350,500 copper (35 gold 5 silver)
                        'notes' => [
                            ['name' => '王都商會匯票', 'name_en' => 'Royal Guild Note', 'value_copper' => 500000],
                        ],
                    ],
                    'traits' => [
                        ['type' => 'skill', 'value' => '宮廷劍術', 'note' => '自幼修習'],
                        ['type' => 'passive', 'value' => '貴族禮儀', 'note' => '舉止從容'],
                        ['type' => 'passive', 'value' => '第三項應被裁切', 'note' => '超過上限'],
                    ],
                ];
            }
        });

        // Step 1: Preview — must NOT mutate worlds.races yet!
        $previewRes = $this->postJson('/v1/characters/preview', [
            'description' => '我叫亞瑟，是一名血族沒落貴族，手持破滅神劍，口袋藏著家徽戒指，帶著金塊與商會匯票',
            'locale' => 'zh-TW',
            'custom_race_requested' => true,
        ], $headers)->assertOk();

        $token = (string) $previewRes->json('data.preview_token');
        $this->assertNotEmpty($token);
        $previewRes
            ->assertJsonPath('data.character_name', '亞瑟')
            ->assertJsonPath('data.race', '血族')
            ->assertJsonPath('data.is_new_world_race', true)
            ->assertJsonPath('data.equipped_items.0.name', '略顯陳舊的鐵長劍')
            ->assertJsonPath('data.equipped_items.0.was_downgraded', true)
            ->assertJsonPath('data.carried_items.0.name', '祖傳家徽戒指')
            ->assertJsonPath('data.gold_bars', 2)
            ->assertJsonPath('data.wallet_copper', 350500)
            ->assertJsonCount(2, 'data.traits');

        // Confirm worlds.races was NOT polluted before user confirmed creation
        $worldBefore = World::query()->find('world_medieval');
        $this->assertFalse(collect($worldBefore?->races ?? [])->contains('key', 'vampire_kin'));

        // Step 2: Confirm creation with preview_token + mandatory star time & age
        $createRes = $this->postJson('/v1/characters', [
            'preview_token' => $token,
            'age' => 180,
            'time_period' => 'evening',
            'starting_star_time' => ['year' => 1100, 'month' => 3, 'day' => 15],
        ], $headers)->assertCreated();

        $charId = (string) $createRes->json('data.id');
        $createRes
            ->assertJsonPath('data.name', '亞瑟')
            ->assertJsonPath('data.age', 180)
            ->assertJsonPath('data.birth_star_year', 920)
            ->assertJsonPath('data.appearance_template', 'custom')
            ->assertJsonPath('data.visibility_profile.race', '血族')
            ->assertJsonPath('data.visibility_profile.appearance_notes_en', 'A pale slender man wearing a worn dark-grey traveling cloak')
            // Only equipped items appear in visible_equipment; carried items stay hidden from first glance
            ->assertJsonCount(1, 'data.visibility_profile.visible_equipment')
            ->assertJsonPath('data.visibility_profile.visible_equipment.0.value', '略顯陳舊的鐵長劍')
            // Self-chosen name & traits recorded on personal identity_card
            ->assertJsonPath('data.identity_card.names.0.value', '亞瑟')
            ->assertJsonPath('data.identity_card.origins.0.value', '沒落貴族')
            ->assertJsonPath('data.identity_card.skills.0.value', '宮廷劍術')
            ->assertJsonPath('data.identity_card.passives.0.value', '貴族禮儀')
            // Unlimited wealth: remainder in wallet + gold_bar + promissory note in inventories
            ->assertJsonPath('data.wallets.0.balance', 350500);

        $inventories = collect($createRes->json('data.inventories'));
        $this->assertSame(2, (int) ($inventories->firstWhere('template_code', 'gold_bar')['quantity'] ?? 0));
        $this->assertNotNull($inventories->firstWhere('original_name', '王都商會匯票'));
        $this->assertNotNull($inventories->firstWhere('original_name', '祖傳家徽戒指'));
        $this->assertSame('intact', $inventories->firstWhere('original_name', '祖傳家徽戒指')['item_status']);

        // ZERO npc_character_knowledge rows written at creation (100% hidden from all NPCs)
        $this->assertSame(0, NpcCharacterKnowledge::query()->where('target_character_id', $charId)->count());

        // New custom race is now idempotently added to worlds.races and public GET /v1/worlds/world_medieval
        $worldAfter = World::query()->find('world_medieval');
        $this->assertTrue(collect($worldAfter?->races ?? [])->contains('key', 'vampire_kin'));

        // Reusing single-use preview_token is rejected
        $this->postJson('/v1/characters', [
            'preview_token' => $token,
            'age' => 20,
            'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1],
        ], $headers)->assertStatus(422);

        // Identity card remains strictly locked against player PATCH
        $this->patchJson("/v1/characters/{$charId}", ['name' => '竄改'], $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'IDENTITY_CARD_LOCKED');
    }

    public function test_stunning_template_narrative_impressions_and_heirloom_preservation(): void
    {
        $headers = ['X-User-Sub' => 'adv-user-bob44', 'X-User-Name' => 'Test'];

        // 1. Quick-create with 'stunning' appearance template -> read-only narrative_impressions without numbers
        $quickRes = $this->postJson('/v1/characters', [
            'race' => '精靈',
            'gender' => '女性',
            'body_type' => '纖細',
            'appearance_template' => 'stunning',
            'visible_equipment' => ['木製旅杖'],
            'age' => 110,
            'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1],
        ], $headers)->assertCreated();

        $quickRes
            ->assertJsonPath('data.appearance_template', 'stunning')
            ->assertJsonPath('data.narrative_impressions.demeanor_note', 'striking');

        // Ensure world_medieval seeded structured race size_tier & base influence
        $world = World::query()->find('world_medieval');
        $elf = collect($world?->races ?? [])->firstWhere('key', 'elf');
        $this->assertSame('medium', $elf['size_tier'] ?? null);
        $this->assertSame(65, $elf['base_allure'] ?? null);

        // 2. Advanced creation preserves high-value heirloom keepsakes while downgrading high-tier combat weapons
        $this->app->instance(CreationParserClientInterface::class, new class implements CreationParserClientInterface
        {
            public function parseCreation(array $payload): array
            {
                return [
                    'status' => 'ok',
                    'character_name' => '伊莉雅',
                    'race' => '人類',
                    'gender' => '女性',
                    'body_type' => '勻稱',
                    'appearance_notes' => '佩戴祖母遺留紅寶石墜飾的銀髮女子',
                    'appearance_notes_en' => 'silver-haired woman wearing an heirloom ruby pendant',
                    'origin_label' => '沒落世家',
                    'equipment' => [
                        [
                            'name' => '神聖炎劍',
                            'name_en' => 'Sacred Flame Sword',
                            'category' => 'weapon',
                            'placement' => 'equipped',
                            'requested_tier' => 5,
                            'downgraded_name' => '普通的鐵長劍',
                            'downgraded_name_en' => 'Ordinary Iron Longsword',
                            'was_downgraded' => true,
                        ],
                        [
                            'name' => '祖母傳家紅寶石墜飾',
                            'name_en' => 'Grandmother Ruby Heirloom Pendant',
                            'category' => 'heirloom',
                            'placement' => 'carried',
                            'requested_tier' => 4,
                            'is_heirloom' => true,
                            'base_value_copper' => 45000,
                            'was_downgraded' => false,
                        ],
                    ],
                ];
            }
        });

        $preview = $this->postJson('/v1/characters/preview', [
            'description' => '帶著價值不菲的祖母傳家紅寶石墜飾與神聖炎劍的旅人',
            'locale' => 'zh-TW',
        ], $headers)->assertOk();

        $preview
            ->assertJsonPath('data.equipped_items.0.was_downgraded', true)
            ->assertJsonPath('data.carried_items.0.name', '祖母傳家紅寶石墜飾')
            ->assertJsonPath('data.carried_items.0.was_downgraded', false)
            ->assertJsonPath('data.carried_items.0.category', 'heirloom')
            ->assertJsonPath('data.carried_items.0.base_value_copper', 45000);

        $token = (string) $preview->json('data.preview_token');
        $confirm = $this->postJson('/v1/characters', [
            'preview_token' => $token,
            'age' => 24,
            'starting_star_time' => ['year' => 1100, 'month' => 4, 'day' => 1],
        ], $headers)->assertCreated();

        $heirloomInv = collect($confirm->json('data.inventories'))->firstWhere('original_name', '祖母傳家紅寶石墜飾');
        $this->assertNotNull($heirloomInv);
        $this->assertSame('heirloom', $heirloomInv['category']);
        $this->assertSame(45000, $heirloomInv['base_value']);
    }
}
