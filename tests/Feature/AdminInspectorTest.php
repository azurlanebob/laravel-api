<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminInspectorTest extends TestCase
{
    use RefreshDatabase;

    private string $privateKeyPem = '';

    /** @var array<string, mixed> */
    private array $jwk = [];

    private const string TEST_CLIENT_ID = 'test-google-client-id.apps.googleusercontent.com';

    private const string TEST_KID = 'test-rsa-kid-1';

    private const string TEST_ADMIN_EMAIL = 'owner@example.com';

    private const string TEST_DEBUG_KEY = 'super-secret-agent-debug-key-999';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $res = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($res);

        $exported = openssl_pkey_export($res, $privPem);
        $this->assertTrue($exported);
        $this->privateKeyPem = (string) $privPem;

        $details = openssl_pkey_get_details($res);
        $this->assertIsArray($details);
        $this->jwk = [
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => self::TEST_KID,
            'n' => $this->base64UrlEncode((string) $details['rsa']['n']),
            'e' => $this->base64UrlEncode((string) $details['rsa']['e']),
        ];

        config([
            'services.google.client_id' => self::TEST_CLIENT_ID,
            'services.google.jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs',
            'services.admin.allowed_emails' => [self::TEST_ADMIN_EMAIL],
            'services.admin.debug_api_key' => self::TEST_DEBUG_KEY,
        ]);

        Http::fake([
            'https://www.googleapis.com/oauth2/v3/certs' => Http::response([
                'keys' => [$this->jwk],
            ], 200, ['Cache-Control' => 'public, max-age=1800']),
        ]);
    }

    public function test_admin_endpoints_reject_unauthenticated_and_non_admin_and_unverified_jwts(): void
    {
        // Unauthenticated
        $this->getJson('/v1/admin/inspector/npcs')->assertStatus(403);
        $this->getJson('/v1/auth/me')->assertStatus(401);

        // Local X-User-Sub bypass MUST NEVER work on /v1/admin/*
        $this->withHeaders(['X-User-Sub' => 'owner-sub'])
            ->getJson('/v1/admin/inspector/npcs')
            ->assertStatus(403);

        // Unsigned / forged base64 JWT claiming admin email must be rejected cryptographically
        $forgedHeader = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'kid' => self::TEST_KID], JSON_THROW_ON_ERROR));
        $forgedPayload = $this->base64UrlEncode(json_encode([
            'iss' => 'https://accounts.google.com',
            'aud' => self::TEST_CLIENT_ID,
            'sub' => 'sub-1',
            'email' => self::TEST_ADMIN_EMAIL,
            'email_verified' => true,
            'exp' => time() + 3600,
        ], JSON_THROW_ON_ERROR));
        $forgedToken = "{$forgedHeader}.{$forgedPayload}.".$this->base64UrlEncode('invalid-signature');

        $this->withToken($forgedToken)->getJson('/v1/admin/inspector/npcs')->assertStatus(403);
        $this->withToken($forgedToken)->getJson('/v1/auth/me')->assertStatus(401);

        // Valid signature for non-whitelisted email -> /v1/auth/me says is_admin: false, /v1/admin/* returns 403
        $playerToken = $this->signJwt([
            'iss' => 'https://accounts.google.com',
            'aud' => self::TEST_CLIENT_ID,
            'sub' => 'player-sub-1',
            'name' => 'Regular Traveler',
            'email' => 'player@example.com',
            'email_verified' => true,
            'exp' => time() + 3600,
        ]);

        $this->withToken($playerToken)
            ->getJson('/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => false,
                'email' => 'player@example.com',
            ]);

        $this->withToken($playerToken)
            ->getJson('/v1/admin/inspector/npcs')
            ->assertStatus(403);

        // Expired token or unverified email or wrong audience -> rejected
        $expiredToken = $this->signJwt([
            'iss' => 'https://accounts.google.com',
            'aud' => self::TEST_CLIENT_ID,
            'sub' => 'admin-sub',
            'email' => self::TEST_ADMIN_EMAIL,
            'email_verified' => true,
            'exp' => time() - 60,
        ]);
        $this->withToken($expiredToken)->getJson('/v1/admin/inspector/npcs')->assertStatus(403);

        $unverifiedEmailToken = $this->signJwt([
            'iss' => 'https://accounts.google.com',
            'aud' => self::TEST_CLIENT_ID,
            'sub' => 'admin-sub',
            'email' => self::TEST_ADMIN_EMAIL,
            'email_verified' => false,
            'exp' => time() + 3600,
        ]);
        $this->withToken($unverifiedEmailToken)->getJson('/v1/admin/inspector/npcs')->assertStatus(403);

        $wrongAudToken = $this->signJwt([
            'iss' => 'https://accounts.google.com',
            'aud' => 'wrong-client-id',
            'sub' => 'admin-sub',
            'email' => self::TEST_ADMIN_EMAIL,
            'email_verified' => true,
            'exp' => time() + 3600,
        ]);
        $this->withToken($wrongAudToken)->getJson('/v1/admin/inspector/npcs')->assertStatus(403);
    }

    public function test_dual_track_google_jwks_and_debug_key_grant_access_and_cache_jwks(): void
    {
        $adminToken = $this->signJwt([
            'iss' => 'https://accounts.google.com',
            'aud' => self::TEST_CLIENT_ID,
            'sub' => 'admin-sub-1',
            'name' => 'World Owner',
            'email' => strtoupper(self::TEST_ADMIN_EMAIL),
            'email_verified' => true,
            'exp' => time() + 3600,
        ]);

        // Track A: Google JWKS
        $this->withToken($adminToken)
            ->getJson('/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => true,
                'auth_mode' => 'google_jwks',
                'email' => self::TEST_ADMIN_EMAIL,
            ]);

        $this->withToken($adminToken)
            ->getJson('/v1/admin/inspector/npcs')
            ->assertOk()
            ->assertJsonPath('meta.world_id', 'world_medieval');

        // JWKS should be cached after first fetch
        Http::assertSentCount(1);

        // Track B: X-Admin-Debug-Key & Bearer debug key
        $this->withHeaders(['X-Admin-Debug-Key' => self::TEST_DEBUG_KEY])
            ->getJson('/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'is_admin' => true,
                'auth_mode' => 'debug_key',
            ]);

        $this->withToken(self::TEST_DEBUG_KEY)
            ->getJson('/v1/admin/inspector/npcs')
            ->assertOk();

        $this->withToken('wrong-bearer')
            ->withHeaders(['X-Admin-Debug-Key' => 'wrong-key'])
            ->getJson('/v1/admin/inspector/npcs')
            ->assertStatus(403);
    }

    public function test_time_slice_inspector_computes_lifespan_attributes_personality_witness_isolation_errand_and_items(): void
    {
        $now = now('UTC');
        $t0 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 1, 'hour' => 8, 'minute' => 0]);
        $t1 = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 3, 'hour' => 6, 'minute' => 6]);
        $tFuture = StarCalendar::toTimestamp(['year' => 1100, 'month' => 1, 'day' => 3, 'hour' => 12, 'minute' => 10]);

        // Seed 2 player characters: Meg at T1 (witness), Arthur at T1 (non-witness)
        DB::table('player_characters')->insert([
            [
                'id' => 'char-meg',
                'user_sub' => 'sub-meg',
                'world_id' => 'world_medieval',
                'name' => 'Meg',
                'is_active' => true,
                'appearance_template' => 'ordinary',
                'starting_star_time' => json_encode(StarCalendar::fromTimestamp($t0)),
                'current_star_time' => json_encode(StarCalendar::fromTimestamp($t1)),
                'current_star_timestamp' => $t1,
                'age' => 21,
                'birth_star_year' => 1079,
                'birth_star_timestamp' => $t0 - (21 * StarCalendar::MINUTES_PER_YEAR),
                'visibility_profile' => json_encode(['race' => '人類', 'gender' => '女性', 'body_type' => '一般體型', 'visible_equipment' => []]),
                'identity_card' => json_encode(['names' => [], 'origins' => [], 'titles' => [], 'skills' => [], 'passives' => [], 'items' => [], 'backstory' => '']),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'char-arthur',
                'user_sub' => 'sub-arthur',
                'world_id' => 'world_medieval',
                'name' => 'Arthur',
                'is_active' => false,
                'appearance_template' => 'ordinary',
                'starting_star_time' => json_encode(StarCalendar::fromTimestamp($t0)),
                'current_star_time' => json_encode(StarCalendar::fromTimestamp($t1)),
                'current_star_timestamp' => $t1,
                'age' => 25,
                'birth_star_year' => 1075,
                'birth_star_timestamp' => $t0 - (25 * StarCalendar::MINUTES_PER_YEAR),
                'visibility_profile' => json_encode(['race' => '人類', 'gender' => '男性', 'body_type' => '一般體型', 'visible_equipment' => []]),
                'identity_card' => json_encode(['names' => [], 'origins' => [], 'titles' => [], 'skills' => [], 'passives' => [], 'items' => [], 'backstory' => '']),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Seed 1 sentient NPC (Mara) & 1 creature NPC (Silver Wolf)
        $birthMara = $t1 - (18 * StarCalendar::MINUTES_PER_YEAR); // 18 yrs old (< 20 adult_age for human -> growing)
        DB::table('npcs')->insert([
            'id' => 'npc-mara',
            'world_id' => 'world_medieval',
            'canonical_name' => 'Woman at the Gate',
            'name' => '門邊女子',
            'translations' => json_encode(['en' => 'Woman at the Gate', 'zh-TW' => '門邊女子'], JSON_UNESCAPED_UNICODE),
            'race' => '人類',
            'gender' => '女性',
            'body_type' => '纖細',
            'size_tier' => 'medium',
            'adult_height_cm' => 165,
            'adult_weight_kg' => 54,
            'base_attributes' => json_encode(['strength' => 50, 'constitution' => 50, 'agility' => 60, 'magic' => 80]),
            'base_allure' => 68,
            'base_presence' => 45,
            'base_threat' => 30,
            'entity_kind' => 'sentient',
            'can_speak' => true,
            'age_at_spawn' => 18,
            'birth_star_timestamp' => $birthMara,
            'natural_lifespan_years' => 100,
            'expected_death_star_timestamp' => $birthMara + (100 * StarCalendar::MINUTES_PER_YEAR),
            'rpg_class' => '旅人',
            'persona_prompt' => 'Secretly searching for her lost brother.',
            'outward_demeanor' => 'Wears a guarded smile.',
            'inner_motivation' => 'Find the silver pendant.',
            'life_goal' => 'Reunite with family.',
            'current_activity' => 'Checking notices at the gate',
            'short_term_goal' => 'Fix cracked buckler',
            'activity_state' => 'holding a worn buckler',
            'surface_persona' => '禮貌淡漠',
            'personality_profile' => json_encode([
                'courage' => 55, 'suspicion' => 60, 'proactivity' => 70,
                'altruism' => 40, 'extroversion' => 45, 'directness' => 30, 'integrity' => 50,
            ]),
            'mobility' => 'companion',
            'companion_tier' => 'quest_companion',
            'companion_purpose' => 'escort',
            'home_location' => '港邊酒館',
            'is_dynamic' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('npcs')->insert([
            'id' => 'npc-silver-wolf',
            'world_id' => 'world_medieval',
            'canonical_name' => 'Silver Hound',
            'name' => '銀毛獵犬',
            'translations' => json_encode(['en' => 'Silver Hound', 'zh-TW' => '銀毛獵犬'], JSON_UNESCAPED_UNICODE),
            'race' => '狗',
            'gender' => '雄性',
            'body_type' => '矯健',
            'size_tier' => 'small',
            'base_allure' => 0,
            'base_presence' => 15,
            'base_threat' => 42,
            'entity_kind' => 'creature',
            'can_speak' => false,
            'age_at_spawn' => 4,
            'birth_star_timestamp' => $t1 - (4 * StarCalendar::MINUTES_PER_YEAR),
            'natural_lifespan_years' => 15,
            'expected_death_star_timestamp' => $t1 + (11 * StarCalendar::MINUTES_PER_YEAR),
            'rpg_class' => '野獸',
            'persona_prompt' => 'Loyal hound',
            'inner_motivation' => 'guarded of unfamiliar scent; seeks dried meat',
            'mobility' => 'companion',
            'mobility_profile' => json_encode([
                'is_mountable' => false,
                'can_fly' => false,
                'base_speed_m_per_min' => 240,
                'sprint_multiplier' => 1.5,
                'sprint_max_duration_minutes' => 20,
                'sprint_cooldown_minutes' => 1440,
            ]),
            'is_dynamic' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Identity rename witnessed ONLY by char-meg at T1 - 1
        DB::table('world_entity_states')->insert([
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'npc_identity',
                'entity_id' => 'npc-mara',
                'status' => 'named',
                'state_payload' => json_encode([
                    'name' => '馬拉',
                    'canonical_name' => 'Mara',
                    'witness_character_ids' => ['char-meg'],
                    'aliases' => ['門邊女子', '馬拉'],
                ], JSON_UNESCAPED_UNICODE),
                'summary_en' => 'Revealed her name as Mara',
                'summary_original' => '自報真名「馬拉」',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $t1 - 1,
                'causal_character_id' => 'char-meg',
                'created_at' => $now->copy()->subMinutes(5),
            ],
            // Errand dispatch at T1 - 2 spanning across T1 (t_split <= T1 < t_arrive < t_leave < t_reunion)
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'npc',
                'entity_id' => 'npc-mara',
                'status' => 'absent',
                'state_payload' => json_encode([
                    'presence_status' => 'errand',
                    'owner_character_id' => 'char-meg',
                    'errand_type' => 'repair',
                    'errand_location' => '鐵匠鋪',
                    'reunion_location' => '港邊酒館',
                    't_split' => $t1 - 2,
                    't_arrive_errand' => $t1 + 10,
                    't_leave_errand' => $t1 + 30,
                    't_reunion' => $t1 + 45,
                    't_timeout' => $t1 + 225,
                    'entrusted_amount' => 30,
                    'repair_cost' => 20,
                    'settled' => false,
                ], JSON_UNESCAPED_UNICODE),
                'summary_en' => 'Set out for smithy to repair buckler',
                'summary_original' => '出發前往鐵匠鋪修盾',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $t1 - 2,
                'causal_character_id' => 'char-meg',
                'created_at' => $now->copy()->subMinutes(4),
            ],
            // Training <= T1 (+25 strength -> clamped to +10 = 20% of 50) + Future training > T1 (+5 agility ignored at T1)
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'actor_training',
                'entity_id' => 'npc-mara',
                'status' => 'active',
                'state_payload' => json_encode(['strength_delta' => 25]),
                'summary_en' => 'Heavy shield drills',
                'summary_original' => '重盾鍛鍊',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $t0,
                'causal_character_id' => 'char-meg',
                'created_at' => $now->copy()->subMinutes(10),
            ],
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'actor_training',
                'entity_id' => 'npc-mara',
                'status' => 'active',
                'state_payload' => json_encode(['agility_delta' => 10]),
                'summary_en' => 'Future footwork training',
                'summary_original' => '未來步法鍛鍊',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $tFuture,
                'causal_character_id' => 'char-arthur',
                'created_at' => $now->copy()->subMinute(),
            ],
        ]);

        // Relationship with Meg (affinity=60, trust=50 -> signal=36+20=56 -> mod=round(14)=14)
        DB::table('npc_player_relationships')->insert([
            'id' => strtoupper((string) Str::ulid()),
            'world_id' => 'world_medieval',
            'npc_id' => 'npc-mara',
            'target_type' => 'character',
            'target_character_id' => 'char-meg',
            'acquaintance_status' => 'friendly',
            'affinity' => 60,
            'trust' => 50,
            'evaluation_summary' => 'Kind traveler who trusts me with coin.',
            'short_term_agenda' => 'Return repaired shield at tavern',
            'pending_hook' => 'Ask about northern ship',
            'pending_debt' => 0,
            'impression_tags' => json_encode(['generous']),
            'recent_thoughts' => json_encode(['She reminds me of home.']),
            'last_interaction_star_timestamp' => $t1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Knowledge: 1 <= T1, 1 > T1 (future isolated)
        DB::table('npc_character_knowledge')->insert([
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'npc_id' => 'npc-mara',
                'target_character_id' => 'char-meg',
                'visibility' => 'character',
                'fact_category' => 'identity',
                'fact_content' => 'Meg carries a royal seal.',
                'source_type' => 'observed',
                'source_actor_name' => '門邊女子',
                'learned_at' => $now->copy()->subMinutes(6),
                'learned_star_time' => json_encode(StarCalendar::fromTimestamp($t0)),
                'learned_star_timestamp' => $t0,
                'is_suspected' => false,
                'created_at' => $now->copy()->subMinutes(6),
                'updated_at' => $now->copy()->subMinutes(6),
            ],
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'npc_id' => 'npc-mara',
                'target_character_id' => 'char-arthur',
                'visibility' => 'character',
                'fact_category' => 'story',
                'fact_content' => 'Arthur revealed a secret map later.',
                'source_type' => 'self_disclosed',
                'source_actor_name' => 'Arthur',
                'learned_at' => $now,
                'learned_star_time' => json_encode(StarCalendar::fromTimestamp($tFuture)),
                'learned_star_timestamp' => $tFuture,
                'is_suspected' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Historical Item Provenance (item previously held by Mara, later transferred to Meg at Tfuture)
        $itemId = strtoupper((string) Str::ulid());
        DB::table('inventories')->insert([
            'id' => $itemId,
            'world_id' => 'world_medieval',
            'owner_type' => 'character',
            'owner_id' => 'char-meg',
            'custom_name' => 'Crested Buckler',
            'original_name' => '紋章圓盾',
            'source_locale' => 'zh-TW',
            'category' => 'armor',
            'quantity' => 1,
            'item_status' => 'maintained',
            'condition_score' => 95,
            'is_trackable' => true,
            'acquired_star_timestamp' => $t0,
            'updated_star_timestamp' => $tFuture,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('world_entity_states')->insert([
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $itemId,
                'status' => 'acquired',
                'state_payload' => json_encode([
                    'item_name' => 'Crested Buckler',
                    'to_owner' => ['owner_type' => 'npc', 'owner_id' => 'npc-mara'],
                ]),
                'summary_en' => 'Mara carried the buckler',
                'summary_original' => '馬拉持有紋章圓盾',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $t0,
                'created_at' => $now->copy()->subMinutes(8),
            ],
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'item',
                'entity_id' => $itemId,
                'status' => 'transferred',
                'state_payload' => json_encode([
                    'item_name' => 'Crested Buckler',
                    'from_owner' => ['owner_type' => 'npc', 'owner_id' => 'npc-mara'],
                    'to_owner' => ['owner_type' => 'character', 'owner_id' => 'char-meg'],
                ]),
                'summary_en' => 'Returned repaired buckler to Meg',
                'summary_original' => '將修好的圓盾交還 Meg',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $tFuture,
                'created_at' => $now,
            ],
        ]);

        $headers = ['X-Admin-Debug-Key' => self::TEST_DEBUG_KEY];

        // 1. List filtering sentient vs creature
        $this->withHeaders($headers)
            ->getJson('/v1/admin/inspector/npcs?entity_kind=creature&as_of_character_id=char-meg')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'npc-silver-wolf');

        // 2. Detail snapshot as of char-meg (witness -> sees 馬拉, growing stage, errand traveling_to_errand, mod=+14, future isolated)
        $megView = $this->withHeaders($headers)
            ->getJson('/v1/admin/inspector/npcs/npc-mara?as_of_character_id=char-meg')
            ->assertOk();

        $megView->assertJsonPath('meta.anchor.mode', 'character');
        $megView->assertJsonPath('snapshot.identity.effective_name', '馬拉');
        $megView->assertJsonPath('snapshot.lifespan.growth_stage', 'growing');
        $megView->assertJsonPath('snapshot.lifespan.adult_age', 20);
        $megView->assertJsonPath('snapshot.lifespan.mortality_status', 'alive');
        $megView->assertJsonPath('snapshot.presence.status', 'errand');
        $megView->assertJsonPath('snapshot.presence.errand_progress.phase', 'traveling_to_errand');
        $megView->assertJsonPath('snapshot.attributes.stats.strength.training_delta', 10);
        $megView->assertJsonPath('snapshot.attributes.stats.strength.effective', 60);
        $megView->assertJsonPath('snapshot.attributes.stats.agility.training_delta', 0); // future training > T1 ignored!
        $megView->assertJsonPath('snapshot.effective_personality_for_anchor.affinity_mod', 14);
        $megView->assertJsonPath('snapshot.effective_personality_for_anchor.altruism', 54);
        $megView->assertJsonPath('snapshot.effective_personality_for_anchor.integrity', 64);
        $megView->assertJsonPath('snapshot.effective_personality_for_anchor.suspicion', 46);
        $megView->assertJsonPath('snapshot.relationships.character_relationships.0.recent_thoughts.0', 'She reminds me of home.');

        // Verify knowledge dual-color future isolation
        $knowledge = $megView->json('snapshot.knowledge.items');
        $this->assertCount(2, $knowledge);
        $this->assertFalse($knowledge[0]['is_future']);
        $this->assertTrue($knowledge[1]['is_future']);

        // Verify historical item provenance includes item transferred away
        $histItems = $megView->json('snapshot.assets_and_trajectory.historical_items');
        $this->assertCount(1, $histItems);
        $this->assertSame($itemId, $histItems[0]['inventory_id']);
        $this->assertFalse($histItems[0]['events'][0]['is_future']);
        $this->assertTrue($histItems[0]['events'][1]['is_future']);

        // 3. Detail snapshot as of char-arthur (NON-witness at same T1 -> keeps base name + isolation note!)
        $arthurView = $this->withHeaders($headers)
            ->getJson('/v1/admin/inspector/npcs/npc-mara?as_of_character_id=char-arthur')
            ->assertOk();
        $arthurView->assertJsonPath('snapshot.identity.effective_name', '門邊女子');
        $this->assertStringContainsString('馬拉', (string) $arthurView->json('snapshot.identity.identity_isolated_reason'));

        // 4. Single item provenance endpoint
        $this->withHeaders($headers)
            ->getJson("/v1/admin/inspector/items/{$itemId}?as_of_star_timestamp={$t1}")
            ->assertOk()
            ->assertJsonPath('item.id', $itemId)
            ->assertJsonPath('provenance.0.is_future', false)
            ->assertJsonPath('provenance.1.is_future', true);

        // 5. Player Characters list & time-slice detail inspector (attributes, physical, relationships, knowledge)
        DB::table('player_characters')->where('id', 'char-meg')->update([
            'adult_height_cm' => 166,
            'adult_weight_kg' => 55,
            'natural_lifespan_years' => 100,
            'base_attributes' => json_encode(['strength' => 52, 'constitution' => 58, 'agility' => 64, 'magic' => 70]),
        ]);
        DB::table('world_entity_states')->insert([
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'actor_training',
                'entity_id' => 'char-meg',
                'status' => 'active',
                'state_payload' => json_encode(['agility_delta' => 6]),
                'summary_en' => 'Archery agility drills',
                'summary_original' => '箭術敏捷鍛鍊',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $t1 - 2,
                'created_at' => $now,
            ],
            [
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => 'world_medieval',
                'entity_type' => 'actor_training',
                'entity_id' => 'char-meg',
                'status' => 'active',
                'state_payload' => json_encode(['magic_delta' => 8]),
                'summary_en' => 'Future arcane meditation',
                'summary_original' => '未來魔力冥想',
                'source_locale' => 'zh-TW',
                'effective_star_timestamp' => $t1 + 360,
                'created_at' => $now,
            ],
        ]);

        $charList = $this->withHeaders($headers)
            ->getJson('/v1/admin/inspector/characters?world_id=world_medieval')
            ->assertOk();
        $charList->assertJsonPath('meta.counts.characters', 2);
        $charList->assertJsonCount(2, 'data');

        $charDetail = $this->withHeaders($headers)
            ->getJson("/v1/admin/inspector/characters/char-meg?world_id=world_medieval&as_of_star_timestamp={$t1}")
            ->assertOk();
        $charDetail->assertJsonPath('snapshot.identity.name', 'Meg');
        $charDetail->assertJsonPath('snapshot.physical.adult_height_cm', 166);
        $charDetail->assertJsonPath('snapshot.physical.adult_weight_kg', 55);
        $charDetail->assertJsonPath('snapshot.attributes.stats.agility.base', 64);
        $charDetail->assertJsonPath('snapshot.attributes.stats.agility.training_delta', 6);
        $charDetail->assertJsonPath('snapshot.attributes.stats.agility.effective', 70);
        // Future training (> T1) must be excluded at anchor T1!
        $charDetail->assertJsonPath('snapshot.attributes.stats.magic.training_delta', 0);
        $charDetail->assertJsonPath('snapshot.attributes.stats.magic.effective', 70);
        $charDetail->assertJsonCount(1, 'snapshot.npc_relationships');
        $charDetail->assertJsonCount(1, 'snapshot.npc_knowledge');
        $charDetail->assertJsonPath('snapshot.npc_knowledge.0.fact_value', 'Meg carries a royal seal.');

        $this->withHeaders($headers)
            ->getJson('/v1/admin/inspector/characters/non-existent-char')
            ->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signJwt(array $claims): string
    {
        $header = $this->base64UrlEncode(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => self::TEST_KID,
        ], JSON_THROW_ON_ERROR));

        $payload = $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signingInput = "{$header}.{$payload}";

        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $this->privateKeyPem, OPENSSL_ALGO_SHA256);
        $this->assertTrue($ok);

        return $signingInput.'.'.$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
