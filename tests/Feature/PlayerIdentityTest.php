<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->postJson('/v1/characters', ['name' => '旅人'])->assertStatus(401);
    }

    public function test_first_login_provisions_minimalist_traveler_and_supports_multi_character_switching(): void
    {
        $token = $this->makeBearerJwt('google-sub-001', '亞瑟');
        $headers = ['Authorization' => "Bearer {$token}"];

        // First call auto-provisions minimalist "旅人" starter
        $listRes = $this->getJson('/v1/characters', $headers);
        $listRes
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '亞瑟')
            ->assertJsonPath('data.0.is_active', true)
            ->assertJsonPath('data.0.visibility_profile.race', '人類')
            ->assertJsonPath('data.0.identity_card.origins.0', '旅人');

        $firstId = (string) $listRes->json('data.0.id');
        $this->assertSame($firstId, $listRes->json('active_character_id'));

        // Create second character with mixed skills (Holy Light + Blacksmithing + Swordsmanship)
        $createRes = $this->postJson('/v1/characters', [
            'name' => '白銀鍛造師・卡爾',
            'visibility_profile' => [
                'race' => '人類',
                'body_type' => '高大結實',
                'appearance_notes' => '圍著沾滿煤灰的皮革圍裙',
                'visible_equipment' => ['略微生鏽的鐵錘', '刻有聖徽的長劍'],
            ],
            'identity_card' => [
                'origins' => ['流亡鐵匠', '聖殿見習生'],
                'titles' => ['港邊的新客'],
                'skills' => ['聖光治癒', '單手劍術', '武器鍛造'],
                'passives' => ['雙手佈滿鍛造繭', '酒量極差'],
                'items' => ['未拆封的推薦信'],
                'backstory' => '曾於邊境鐵匠鋪修行，偶然覺醒微弱聖光。',
            ],
        ], $headers);

        $createRes
            ->assertCreated()
            ->assertJsonPath('data.name', '白銀鍛造師・卡爾')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.identity_card.skills.0', '聖光治癒')
            ->assertJsonPath('data.identity_card.skills.2', '武器鍛造');

        $secondId = (string) $createRes->json('data.id');

        // Patch partial update preserves untouched fields
        $this->patchJson("/v1/characters/{$secondId}", [
            'identity_card' => [
                'titles' => ['港邊的新客', '持光鍛造師'],
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.identity_card.titles.1', '持光鍛造師')
            ->assertJsonPath('data.identity_card.skills.0', '聖光治癒')
            ->assertJsonPath('data.visibility_profile.body_type', '高大結實');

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

    public function test_npc_knowledge_allows_multi_source_multi_date_records_and_enforces_ownership(): void
    {
        $ownerHeaders = ['X-User-Sub' => 'user-a', 'X-User-Name' => '艾琳的朋友'];
        $otherHeaders = ['X-User-Sub' => 'user-b', 'X-User-Name' => '陌生人'];

        $charRes = $this->postJson('/v1/characters', [
            'name' => '雷歐',
            'identity_card' => ['skills' => ['武器鍛造']],
        ], $ownerHeaders)->assertCreated();

        $charId = (string) $charRes->json('data.id');

        // Record same fact twice from different sources & dates (must both persist)
        $r1 = $this->postJson("/v1/characters/{$charId}/npc-knowledge", [
            'npc_id' => 'npc-innkeeper',
            'fact_category' => 'skill',
            'fact_content' => '會打鐵與修復武器',
            'source_type' => 'self_disclosed',
            'source_actor_id' => 'user-a',
            'source_actor_name' => '雷歐',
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
            'fact_category' => 'passive',
            'fact_content' => '右手有長期握劍的厚繭',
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
            ->assertJsonPath('data.0.source_type', 'observed');

        // Ownership isolation: another user gets 404
        $this->patchJson("/v1/characters/{$charId}", ['name' => '劫持'], $otherHeaders)->assertStatus(404);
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
