<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class NpcCanonicalNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_npcs_and_worldpack_have_canonical_name_and_11_locale_translations(): void
    {
        $this->assertTrue(Schema::hasColumns('npcs', ['canonical_name', 'translations']));

        $innkeeper = DB::table('npcs')->where('id', 'npc-innkeeper')->first();
        $this->assertNotNull($innkeeper);
        $this->assertSame('Innkeeper · Irene', $innkeeper->canonical_name);
        $innTr = json_decode((string) $innkeeper->translations, true);
        $this->assertIsArray($innTr);
        $this->assertCount(11, $innTr);
        $this->assertSame('老闆娘・艾琳', $innTr['zh-TW']);
        $this->assertSame('女将・アイリーン', $innTr['ja']);

        $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
        $this->assertNotNull($knight);
        $this->assertSame('Wandering Blade · Raine', $knight->canonical_name);
        $knightTr = json_decode((string) $knight->translations, true);
        $this->assertIsArray($knightTr);
        $this->assertCount(11, $knightTr);
        $this->assertSame('流浪劍士・雷恩', $knightTr['zh-TW']);
        $this->assertSame('流浪の剣士・レイン', $knightTr['ja']);

        $world = DB::table('worlds')->where('id', 'world_medieval')->first();
        $this->assertNotNull($world);
        $rules = json_decode((string) $world->genre_rules, true);
        $this->assertArrayNotHasKey('default_npcs', $rules);
        $this->assertIsArray($rules['initial_residents'] ?? null);
        $this->assertContains('虎式坦克', $rules['forbidden_concepts'] ?? []);
        $byId = [];
        foreach ($rules['initial_residents'] as $npc) {
            $byId[$npc['id']] = $npc;
        }
        $this->assertSame('Innkeeper · Irene', $byId['npc-innkeeper']['canonical_name'] ?? null);
        $this->assertSame('Wandering Blade · Raine', $byId['npc-knight']['canonical_name'] ?? null);
        $this->assertSame('Wandering Blade · Raine', $byId['npc-knight']['translations']['en'] ?? null);

        $innState = DB::table('world_entity_states')
            ->where('world_id', 'world_medieval')
            ->where('entity_type', 'npc')
            ->where('entity_id', 'npc-innkeeper')
            ->first();
        $this->assertNotNull($innState);
        $this->assertSame('present', $innState->status);

        $knightState = DB::table('world_entity_states')
            ->where('world_id', 'world_medieval')
            ->where('entity_type', 'npc')
            ->where('entity_id', 'npc-knight')
            ->first();
        $this->assertNotNull($knightState);
        $this->assertSame('present', $knightState->status);
    }

    public function test_storybook_projects_localized_npc_names_and_searches_across_locales(): void
    {
        $resEn = $this->getJson('/v1/storybooks?world_id=world_medieval&type=npc&locale=en&search=Raine');
        $resEn->assertOk();
        $itemsEn = $resEn->json('data');
        $this->assertCount(1, $itemsEn);
        $this->assertSame('npc-knight', $itemsEn[0]['entity_id']);
        $this->assertSame('Wandering Blade · Raine', $itemsEn[0]['name']);
        $this->assertSame('Wandering Blade · Raine', $itemsEn[0]['canonical_name']);
        $this->assertSame('流浪劍士・雷恩', $itemsEn[0]['translations']['zh-TW']);

        $resJa = $this->getJson('/v1/storybooks/npc/npc-knight?world_id=world_medieval&locale=ja');
        $resJa->assertOk();
        $this->assertSame('流浪の剣士・レイン', $resJa->json('data.profile.name'));
        $this->assertSame('Wandering Blade · Raine', $resJa->json('data.profile.canonical_name'));
    }

    public function test_item_timeline_projects_localized_npc_holder_names(): void
    {
        $now = now('UTC');
        $invId = '01JFINVENTORY0000000000099';
        DB::table('inventories')->insert([
            'id' => $invId,
            'world_id' => 'world_medieval',
            'owner_type' => 'npc',
            'owner_id' => 'npc-knight',
            'custom_name' => 'Rune Blade',
            'quantity' => 1,
            'item_status' => 'equipped',
            'is_trackable' => true,
            'condition_score' => 100,
            'acquired_star_timestamp' => 570240000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('world_entity_states')->insert([
            'id' => '01JFWESTATE000000000000099',
            'world_id' => 'world_medieval',
            'entity_type' => 'item',
            'entity_id' => $invId,
            'status' => 'transferred',
            'state_payload' => json_encode([
                'to_owner' => ['owner_type' => 'npc', 'owner_id' => 'npc-knight'],
            ], JSON_UNESCAPED_UNICODE),
            'summary_en' => 'Picked up by the wandering swordsman.',
            'effective_star_timestamp' => 570240000,
            'created_at' => $now,
        ]);

        $resEn = $this->getJson("/v1/items/{$invId}/timeline?world_id=world_medieval&locale=en");
        $resEn->assertOk();
        $this->assertStringContainsString('Wandering Blade · Raine', (string) $resEn->json('data.current_holder.label'));

        $resTw = $this->getJson("/v1/items/{$invId}/timeline?world_id=world_medieval&locale=zh-TW");
        $resTw->assertOk();
        $this->assertStringContainsString('流浪劍士・雷恩', (string) $resTw->json('data.current_holder.label'));
    }
}
