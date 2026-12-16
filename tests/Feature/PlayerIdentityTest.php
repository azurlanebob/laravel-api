<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PlayerIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function makeBearerJwt(string $sub, string $name): string
    {
        $header = rtrim(strtr(base64_encode('{"alg":"RS256","typ":"JWT"}'), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode((string) json_encode([
            'sub' => $sub,
            'name' => $name,
            'exp' => time() + 3600,
        ])), '+/', '-_'), '=');

        return "{$header}.{$payload}.sig";
    }

    public function test_requires_authenticated_user_context(): void
    {
        $this->getJson('/v1/characters')->assertStatus(401);
        $this->postJson('/v1/characters', [])->assertStatus(401);
        $this->patchJson('/v1/characters/01JCHAR0000000000000000001', ['name' => '駭客'])->assertStatus(401);
    }

    public function test_first_login_provisions_nameless_traveler_and_locks_manual_card_edits(): void
    {
        // Google JWT carries display name "亞瑟", but canonical rule forbids pre-filling character name
        $token = $this->makeBearerJwt('google-sub-001', '亞瑟');
        $headers = ['Authorization' => "Bearer {$token}"];

        // First call auto-provisions minimalist "無名旅人" with default "一般長相"
        $listRes = $this->getJson('/v1/characters', $headers);
        $listRes
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '無名旅人')
            ->assertJsonPath('data.0.is_active', true)
            ->assertJsonPath('data.0.visibility_profile.race', '人類')
            ->assertJsonPath('data.0.visibility_profile.appearance_notes', '一般長相')
            ->assertJsonPath('data.0.identity_card.origins.0.value', '旅人')
            ->assertJsonPath('data.0.identity_card.origins.0.status', 'confirmed');

        $firstId = (string) $listRes->json('data.0.id');
        $this->assertSame($firstId, $listRes->json('active_character_id'));

        // Creating a second character ignores player-supplied custom name/skills/titles
        $createRes = $this->postJson('/v1/characters', [
            'name' => '自填作弊名',
            'appearance_template' => 'rugged',
            'visibility_profile' => [
                'visible_equipment' => ['神聖大劍'],
            ],
            'identity_card' => [
                'titles' => ['天下第一聖騎士'],
                'skills' => ['滅世禁咒'],
            ],
        ], $headers);

        $createRes
            ->assertCreated()
            ->assertJsonPath('data.name', '無名旅人')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.visibility_profile.body_type', '高大結實')
            ->assertJsonCount(0, 'data.visibility_profile.visible_equipment')
            ->assertJsonCount(0, 'data.identity_card.titles')
            ->assertJsonCount(0, 'data.identity_card.skills');

        $secondId = (string) $createRes->json('data.id');

        // Player manual PATCH edits are strictly forbidden (403)
        $this->patchJson("/v1/characters/{$secondId}", [
            'name' => '手動改名',
            'identity_card' => [
                'titles' => ['聖騎士'],
            ],
        ], $headers)->assertStatus(403);

        // Activate back to first character
        $this->postJson("/v1/characters/{$firstId}/activate", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $firstId)
            ->assertJsonPath('data.is_active', true);

        $this->getJson('/v1/characters', $headers)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('active_character_id', $firstId);
    }

    public function test_normalizes_legacy_string_tags_and_story_driven_suspected_and_historical_entries(): void
    {
        $headers = ['X-User-Sub' => 'user-legacy', 'X-User-Name' => 'Test'];

        $char = PlayerCharacter::query()->create([
            'id' => '01JLEGACYCHAR0000000000001',
            'user_sub' => 'user-legacy',
            'name' => '亞瑟',
            'is_active' => true,
            'visibility_profile' => [
                'race' => '人類',
                'body_type' => '勻稱',
                'appearance_notes' => '',
                'visible_equipment' => ['生鏽鐵劍'],
            ],
            'identity_card' => [
                'names' => [
                    ['value' => '亞瑟', 'status' => 'suspected', 'recorded_at' => '2026-12-16T10:00:00Z', 'note' => '先對老闆娘自稱亞瑟'],
                    ['value' => '雷歐', 'status' => 'suspected', 'recorded_at' => '2026-12-16T10:05:00Z', 'note' => '又對雷恩改口自稱雷歐'],
                ],
                'origins' => ['旅人'],
                'titles' => [
                    ['value' => '見習劍士', 'status' => 'historical', 'recorded_at' => '2026-12-16T09:00:00Z', 'note' => '初入冒險者公會'],
                    ['value' => '正式騎士', 'status' => 'confirmed', 'recorded_at' => '2026-12-16T11:00:00Z', 'note' => '晉升騎士'],
                ],
                'skills' => ['單手劍術'],
                'passives' => [],
                'items' => [],
                'backstory' => '',
            ],
        ]);

        $res = $this->getJson('/v1/characters', $headers)->assertOk();
        $res->assertJsonPath('data.0.id', $char->id)
            ->assertJsonPath('data.0.visibility_profile.appearance_notes', '一般長相')
            ->assertJsonPath('data.0.visibility_profile.visible_equipment.0.value', '生鏽鐵劍')
            ->assertJsonPath('data.0.visibility_profile.visible_equipment.0.status', 'confirmed')
            ->assertJsonPath('data.0.identity_card.names.0.value', '亞瑟')
            ->assertJsonPath('data.0.identity_card.names.0.status', 'suspected')
            ->assertJsonPath('data.0.identity_card.names.1.value', '雷歐')
            ->assertJsonPath('data.0.identity_card.names.1.status', 'suspected')
            ->assertJsonPath('data.0.identity_card.titles.0.status', 'historical')
            ->assertJsonPath('data.0.identity_card.titles.1.status', 'confirmed')
            ->assertJsonPath('data.0.identity_card.skills.0.value', '單手劍術');

        // Verify migration seeded NPC personality_profile & life_goal on npcs table
        $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
        $this->assertNotNull($knight);
        $this->assertNotEmpty($knight->life_goal);
        $profile = json_decode((string) $knight->personality_profile, true);
        $this->assertSame(85, $profile['suspicion_level']);
    }

    public function test_npc_knowledge_allows_multi_source_multi_date_and_suspicion_records(): void
    {
        $ownerHeaders = ['X-User-Sub' => 'user-a', 'X-User-Name' => '艾琳的朋友'];
        $otherHeaders = ['X-User-Sub' => 'user-b', 'X-User-Name' => '陌生人'];

        $charRes = $this->postJson('/v1/characters', [], $ownerHeaders)->assertCreated();
        $charId = (string) $charRes->json('data.id');

        // Record same fact twice from different sources & dates (must both persist)
        $r1 = $this->postJson("/v1/characters/{$charId}/npc-knowledge", [
            'npc_id' => 'npc-innkeeper',
            'fact_category' => 'skill',
            'fact_content' => '會打鐵與修復武器',
            'source_type' => 'self_disclosed',
            'source_actor_id' => 'user-a',
            'source_actor_name' => '無名旅人',
            'room_id' => 'tavern-1',
            'learned_at' => '2026-12-15T10:00:00Z',
        ], $ownerHeaders)->assertCreated();

        $r2 = $this->postJson("/v1/characters/{$charId}/npc-knowledge", [
            'npc_id' => 'npc-innkeeper',
            'fact_category' => 'skill',
            'fact_content' => '會打鐵與修復武器',
            'source_type' => 'heard_from_player',
            'source_actor_id' => 'user-c',
            'source_actor_name' => '吟遊詩人・洛克',
            'room_id' => 'tavern-1',
            'learned_at' => '2026-12-16T09:30:00Z',
        ], $ownerHeaders)->assertCreated();

        $this->postJson("/v1/characters/{$charId}/npc-knowledge", [
            'npc_id' => 'npc-knight',
            'fact_category' => 'suspicion',
            'fact_content' => '外觀陰暗卻自稱聖騎士，令人懷疑真實身分',
            'source_type' => 'observed',
            'source_actor_name' => '流浪劍士・雷恩',
            'room_id' => 'tavern-1',
            'learned_at' => '2026-12-16T11:00:00Z',
        ], $ownerHeaders)->assertCreated();

        // Both innkeeper records exist, and npc_id filter isolates per NPC
        $this->getJson("/v1/characters/{$charId}/npc-knowledge?npc_id=npc-innkeeper", $ownerHeaders)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $r2->json('data.id'))
            ->assertJsonPath('data.0.source_type', 'heard_from_player')
            ->assertJsonPath('data.1.id', $r1->json('data.id'))
            ->assertJsonPath('data.1.source_type', 'self_disclosed');

        $this->getJson("/v1/characters/{$charId}/npc-knowledge?npc_id=npc-knight", $ownerHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.fact_category', 'suspicion')
            ->assertJsonPath('data.0.source_type', 'observed');

        // Ownership isolation: another user gets 404 on knowledge, 403 on PATCH
        $this->getJson("/v1/characters/{$charId}/npc-knowledge", $otherHeaders)->assertStatus(404);

        // Delete one knowledge record
        $firstKnowledgeId = (string) $r1->json('data.id');
        $this->deleteJson("/v1/characters/{$charId}/npc-knowledge/{$firstKnowledgeId}", [], $ownerHeaders)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->getJson("/v1/characters/{$charId}/npc-knowledge?npc_id=npc-innkeeper", $ownerHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
