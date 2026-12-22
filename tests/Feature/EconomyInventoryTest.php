<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Economy\Models\Currency;
use App\Modules\Economy\Models\InventoryItem;
use App\Modules\Economy\Models\Wallet;
use App\Modules\World\Models\World;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class EconomyInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_seeds_medieval_currency_gold_bar_templates_and_default_npc_assets(): void
    {
        foreach (['currencies', 'wallets', 'item_templates', 'inventories'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected {$table} table to exist");
            $this->assertTrue(Schema::hasColumn($table, 'world_id'), "Expected world_id column on {$table}");
        }

        // Pre-reserved BOB-22 fate columns on inventories
        foreach ([
            'is_trackable',
            'condition_score',
            'placement_state',
            'placement_note',
            'dropped_at_star_timestamp',
            'last_evaluated_star_timestamp',
            'terminated_star_timestamp',
        ] as $col) {
            $this->assertTrue(Schema::hasColumn('inventories', $col), "Expected BOB-22 column {$col} on inventories");
        }

        $currency = Currency::query()->where('world_id', 'world_medieval')->where('code', 'orion_standard')->first();
        $this->assertNotNull($currency);
        $this->assertTrue($currency->is_default);

        $breakdown = $currency->breakdownBalance(20305);
        $byKey = collect($breakdown)->keyBy('key');
        $this->assertSame(2, $byKey['gold']['amount']);
        $this->assertSame(3, $byKey['silver']['amount']);
        $this->assertSame(5, $byKey['copper']['amount']);

        $goldBar = DB::table('item_templates')->where('world_id', 'world_medieval')->where('code', 'gold_bar')->first();
        $this->assertNotNull($goldBar);
        $this->assertSame('currency_item', $goldBar->category);
        $this->assertSame(1000000, (int) $goldBar->base_value);
        $this->assertSame('{}', trim((string) $goldBar->base_stats));

        // Default NPC wallets & inventories seeded (back-end state only)
        $innkeeperWallet = DB::table('wallets')
            ->where('world_id', 'world_medieval')
            ->where('owner_type', 'npc')
            ->where('owner_id', 'npc-innkeeper')
            ->first();
        $this->assertNotNull($innkeeperWallet);
        $this->assertSame(5000, (int) $innkeeperWallet->balance);

        $knightSword = DB::table('inventories')
            ->where('world_id', 'world_medieval')
            ->where('owner_type', 'npc')
            ->where('owner_id', 'npc-knight')
            ->where('template_id', 'tpl_rune_longsword')
            ->first();
        $this->assertNotNull($knightSword);
        $this->assertSame('equipped', $knightSword->item_status);
    }

    public function test_character_creation_provisions_starter_wallet_and_inventories_and_enforces_readonly_api(): void
    {
        $ownerHeaders = ['X-User-Sub' => 'user-econ-1', 'X-User-Name' => '旅人'];
        $otherHeaders = ['X-User-Sub' => 'user-econ-2', 'X-User-Name' => '窺視者'];

        $createRes = $this->postJson('/v1/characters', [
            'age' => 22,
            'starting_star_time' => ['year' => 1100, 'month' => 4, 'day' => 10, 'hour' => 8, 'minute' => 0],
            'visibility_profile' => [
                'race' => '人類',
                'gender' => '男性',
                'body_type' => '勻稱',
                'appearance_template' => 'travel_worn',
                'visible_equipment' => ['木製旅杖', '防風銅提燈'],
            ],
        ], $ownerHeaders)->assertCreated();

        $charId = (string) $createRes->json('data.id');
        $createRes
            ->assertJsonPath('data.wallets.0.currency_id', 'orion_standard')
            ->assertJsonPath('data.wallets.0.balance', 50)
            ->assertJsonCount(2, 'data.inventories')
            ->assertJsonPath('data.inventories.0.template_code', 'wooden_staff')
            ->assertJsonPath('data.inventories.0.item_status', 'equipped')
            ->assertJsonPath('data.inventories.1.template_code', 'brass_lantern');

        // Read-only character assets endpoint
        $assetsRes = $this->getJson("/v1/characters/{$charId}/assets", $ownerHeaders)->assertOk();
        $assetsRes
            ->assertJsonPath('data.character_id', $charId)
            ->assertJsonPath('data.wallets.0.balance', 50)
            ->assertJsonPath('data.wallets.0.breakdown.2.key', 'copper')
            ->assertJsonPath('data.wallets.0.breakdown.2.amount', 50)
            ->assertJsonCount(2, 'data.inventories');

        // Player cannot manually mutate wallet or inventory (403 locked)
        $this->patchJson("/v1/characters/{$charId}/assets", ['balance' => 999999], $ownerHeaders)
            ->assertStatus(403)
            ->assertJsonPath('code', 'IDENTITY_CARD_LOCKED');
        $this->postJson("/v1/characters/{$charId}/assets", ['item' => 'gold_bar'], $ownerHeaders)
            ->assertStatus(403)
            ->assertJsonPath('code', 'IDENTITY_CARD_LOCKED');

        // Another user cannot view this character's assets
        $this->getJson("/v1/characters/{$charId}/assets", $otherHeaders)->assertStatus(404);
        // Unauthenticated requests are rejected
        $this->getJson("/v1/characters/{$charId}/assets")->assertStatus(401);

        // Public world currencies endpoint
        $this->getJson('/v1/worlds/world_medieval/currencies')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'orion_standard');
    }

    public function test_currency_less_world_provisions_character_with_empty_wallets(): void
    {
        World::query()->create([
            'id' => 'world_barter',
            'name' => '荒野以物易物',
            'display_name' => 'Barter Wilds',
            'slug' => 'barter-wilds',
            'genre' => 'survival',
            'is_active' => true,
            'default_locale' => 'en',
            'genre_rules' => ['world_prompt' => 'A world without coined money.'],
            'calendar_config' => ['canonical_id' => 'star', 'canonical_era_label' => '星歷', 'default_start_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]],
            'races' => [['key' => 'human', 'label' => '人類']],
            'occupation_baselines' => [],
            'starting_character_policy' => ['default_age' => 20, 'default_appearance_template' => 'ordinary', 'visible_equipment_whitelist' => []],
            'visual_pipeline' => ['style_label' => 'Realistic'],
        ]);

        $headers = ['X-User-Sub' => 'user-barter', 'X-User-Name' => '荒原客'];
        $res = $this->postJson('/v1/characters', [
            'world_id' => 'world_barter',
            'age' => 25,
            'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
        ], $headers)->assertCreated();

        $res->assertJsonCount(0, 'data.wallets');
        $this->getJson('/v1/worlds/world_barter/currencies')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Confirm gold_bar & inventory model works in isolated DB
        $charId = (string) $res->json('data.id');
        InventoryItem::query()->create([
            'id' => strtoupper((string) Str::ulid()),
            'world_id' => 'world_barter',
            'owner_type' => InventoryItem::OWNER_CHARACTER,
            'owner_id' => $charId,
            'custom_name' => 'Flint Knife',
            'original_name' => '燧石小刀',
            'source_locale' => 'zh-TW',
            'translations' => ['en' => 'Flint Knife', 'zh-TW' => '燧石小刀'],
            'category' => 'weapon',
            'quantity' => 1,
            'item_status' => InventoryItem::STATUS_INTACT,
            'is_trackable' => true,
            'condition_score' => 95,
        ]);

        $this->getJson("/v1/characters/{$charId}/assets", $headers)
            ->assertOk()
            ->assertJsonCount(0, 'data.wallets')
            ->assertJsonCount(1, 'data.inventories')
            ->assertJsonPath('data.inventories.0.canonical_name', 'Flint Knife');
    }
}
