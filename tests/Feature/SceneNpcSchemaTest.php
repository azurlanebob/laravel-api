<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SceneNpcSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_npcs_and_room_npcs_support_mobility_and_scene_presence_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('npcs', [
            'id',
            'name',
            'race',
            'rpg_class',
            'persona_prompt',
            'speaking_style',
            'life_goal',
            'personality_profile',
            'mobility',
            'home_location',
            'appearance_summary',
            'appearance_seed_prompt',
            'visual_seed',
            'is_dynamic',
            'spawned_room_id',
        ]));

        $this->assertTrue(Schema::hasColumns('actor_avatars', [
            'id',
            'actor_type',
            'actor_id',
            'effective_star_time',
            'effective_star_timestamp',
            'image_url',
            'visual_prompt',
            'appearance_delta',
            'trigger_reason',
            'source_message_id',
            'created_at',
        ]));

        $this->assertTrue(Schema::hasColumns('room_npcs', [
            'room_id',
            'npc_id',
            'location',
            'is_active',
            'is_engaged',
            'mood',
            'discovered_star_timestamp',
        ]));

        $innkeeper = DB::table('npcs')->where('id', 'npc-innkeeper')->first();
        $this->assertNotNull($innkeeper);
        $this->assertSame('anchored', $innkeeper->mobility);
        $this->assertSame('港邊酒館', $innkeeper->home_location);
        $this->assertNotEmpty($innkeeper->appearance_summary);

        $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
        $this->assertNotNull($knight);
        $this->assertSame('anchored', $knight->mobility);
        $this->assertSame('港邊酒館', $knight->home_location);

        $roomNpcs = DB::table('room_npcs')->where('room_id', 'tavern-1')->orderBy('npc_id')->get();
        $this->assertCount(2, $roomNpcs);
        $this->assertSame('港邊酒館', $roomNpcs[0]->location);
        $this->assertSame(1, (int) $roomNpcs[0]->is_active);
        $this->assertSame(1, (int) $roomNpcs[0]->is_engaged);

        $this->assertSame('https://cdn.azurlane.uk/npcs/npc-innkeeper/0_initial.jpg', $innkeeper->avatar_url);
        $this->assertNotEmpty($innkeeper->appearance_seed_prompt);
        $this->assertNotNull($innkeeper->visual_seed);

        $avatars = DB::table('actor_avatars')->orderBy('id')->get();
        $this->assertCount(2, $avatars);
        $this->assertSame('npc', $avatars[0]->actor_type);
        $this->assertSame('npc-innkeeper', $avatars[0]->actor_id);
        $this->assertSame(0, (int) $avatars[0]->effective_star_timestamp);
        $this->assertSame('initial_spawn', $avatars[0]->trigger_reason);
    }
}
