<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Services\PlayerCharacterService;
use App\Modules\PlayerIdentity\Support\StarCalendar;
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
        $this->postJson('/v1/characters', [
            'age' => 20,
            'starting_star_time' => ['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 18, 'minute' => 30],
        ])->assertStatus(401);
    }

    public function test_calendars_and_regions_endpoint_returns_star_and_orion_calendars(): void
    {
        $res = $this->getJson('/v1/calendars')->assertOk();

        $res
            ->assertJsonPath('calendars.0.id', 'star')
            ->assertJsonPath('calendars.0.year_offset', 0)
            ->assertJsonPath('calendars.1.id', 'orion')
            ->assertJsonPath('calendars.1.year_offset', -1000)
            ->assertJsonCount(3, 'regions');
    }

    public function test_first_login_provisions_nameless_traveler_ignoring_google_name_and_locks_patch(): void
    {
        $token = $this->makeBearerJwt('google-sub-001', '亞瑟');
        $headers = ['Authorization' => "Bearer {$token}"];

        // First call auto-provisions "無名旅人" (never uses Google display name)
        $listRes = $this->getJson('/v1/characters', $headers);
        $listRes
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '無名旅人')
            ->assertJsonPath('data.0.is_active', true)
            ->assertJsonPath('data.0.appearance_template', 'ordinary')
            ->assertJsonPath('data.0.visibility_profile.appearance_notes', '一般長相')
            ->assertJsonPath('data.0.starting_star_time.year', 1100)
            ->assertJsonPath('data.0.age', 20)
            ->assertJsonPath('data.0.birth_star_year', 1080)
            ->assertJsonPath('data.0.identity_card.origins.0', '旅人');

        $firstId = (string) $listRes->json('data.0.id');
        $this->assertSame($firstId, $listRes->json('active_character_id'));

        // Create second character: unlimited age (e.g. 450-year-old necromancer), mandatory starting_star_time,
        // ignores any attempt to inject manual name or skills
        $createRes = $this->postJson('/v1/characters', [
            'name' => '偷渡自訂名字',
            'age' => 450,
            'starting_star_time' => [
                'year' => 1100,
                'month' => 3,
                'day' => 15,
                'hour' => 18,
                'minute' => 30,
            ],
            'visibility_profile' => [
                'race' => '人類',
                'gender' => '男性',
                'body_type' => '修長',
                'appearance_template' => 'mysterious_hooded',
                'visible_equipment' => ['木製旅杖'],
            ],
            'identity_card' => [
                'skills' => ['禁忌死靈術'],
            ],
        ], $headers);

        $createRes
            ->assertCreated()
            ->assertJsonPath('data.name', '無名旅人')
            ->assertJsonPath('data.age', 450)
            ->assertJsonPath('data.birth_star_year', 650)
            ->assertJsonPath('data.starting_star_time.month', 3)
            ->assertJsonPath('data.starting_star_time.day', 15)
            ->assertJsonPath('data.visibility_profile.appearance_template', 'mysterious_hooded')
            ->assertJsonPath('data.identity_card.skills', [])
            ->assertJsonPath('data.is_active', true);

        $secondId = (string) $createRes->json('data.id');

        // Player manual PATCH on identity card is strictly locked (403 Forbidden)
        $this->patchJson("/v1/characters/{$secondId}", [
            'name' => '我想強行改名',
            'identity_card' => ['titles' => ['自封英雄']],
        ], $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'IDENTITY_CARD_LOCKED');

        // Activate back to first character
        $this->postJson("/v1/characters/{$firstId}/activate", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $firstId)
            ->assertJsonPath('data.is_active', true);
    }

    public function test_story_append_only_card_update_preserves_history_and_marks_contradiction_suspected(): void
    {
        $service = app(PlayerCharacterService::class);
        $created = $service->createCharacter('user-story-1', [
            'age' => 24,
            'starting_star_time' => ['year' => 1100, 'month' => 3, 'day' => 1, 'hour' => 12, 'minute' => 0],
        ]);
        $charId = (string) $created['id'];

        $updated1 = $service->appendStoryCardEvent('user-story-1', $charId, 'name', '亞瑟');
        $this->assertSame('亞瑟', $updated1['name']);

        // Claiming a second conflicting name preserves both and marks the conflict as suspected
        $updated2 = $service->appendStoryCardEvent('user-story-1', $charId, 'name', '雷歐');
        $this->assertSame('亞瑟', $updated2['name']);
        $this->assertContains('雷歐', $updated2['identity_card']['titles']);
        $this->assertContains('雷歐', $updated2['suspected_fields']['name']);
        $this->assertCount(3, $updated2['card_history']);
        $this->assertTrue($updated2['card_history'][2]['suspected']);
    }

    public function test_npc_knowledge_enforces_star_calendar_causality_and_ownership(): void
    {
        $ownerHeaders = ['X-User-Sub' => 'user-a', 'X-User-Name' => '旅人甲'];
        $otherHeaders = ['X-User-Sub' => 'user-b', 'X-User-Name' => '陌生人'];

        $charRes = $this->postJson('/v1/characters', [
            'age' => 25,
            'starting_star_time' => ['year' => 1100, 'month' => 3, 'day' => 15, 'hour' => 18, 'minute' => 30],
        ], $ownerHeaders)->assertCreated();

        $charId = (string) $charRes->json('data.id');

        // Record fact at Star Year 1100-03-15 18:30
        $r1 = $this->postJson("/v1/characters/{$charId}/npc-knowledge", [
            'npc_id' => 'npc-innkeeper',
            'fact_category' => 'skill',
            'fact_content' => '會打鐵與修復武器',
            'source_type' => 'self_disclosed',
            'source_actor_id' => 'user-a',
            'source_actor_name' => '無名旅人',
            'room_id' => 'tavern-1',
            'learned_star_time' => ['year' => 1100, 'month' => 3, 'day' => 15, 'hour' => 18, 'minute' => 30],
        ], $ownerHeaders)->assertCreated();

        // Record future fact at Star Year 1102-01-01 08:00 (should be hidden when querying as of 1100!)
        $r2 = $this->postJson("/v1/characters/{$charId}/npc-knowledge", [
            'npc_id' => 'npc-innkeeper',
            'fact_category' => 'identity',
            'fact_content' => '其實名叫卡爾',
            'source_type' => 'heard_from_player',
            'source_actor_id' => 'user-c',
            'source_actor_name' => '吟遊詩人・洛克',
            'room_id' => 'tavern-1',
            'learned_star_time' => ['year' => 1102, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0],
        ], $ownerHeaders)->assertCreated();

        // Query at character's current time (1100-03-15): future 1102 knowledge is isolated!
        $this->getJson("/v1/characters/{$charId}/npc-knowledge?npc_id=npc-innkeeper", $ownerHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $r1->json('data.id'))
            ->assertJsonPath('data.0.learned_star_time.year', 1100);

        // Query as of 1103 returns both
        $ts1103 = StarCalendar::toTimestamp(['year' => 1103, 'month' => 1, 'day' => 1, 'hour' => 0, 'minute' => 0]);
        $this->getJson("/v1/characters/{$charId}/npc-knowledge?npc_id=npc-innkeeper&as_of_star_timestamp={$ts1103}", $ownerHeaders)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $r2->json('data.id'));

        // Ownership isolation: another user gets 404
        $this->getJson("/v1/characters/{$charId}/npc-knowledge", $otherHeaders)->assertStatus(404);
    }
}
