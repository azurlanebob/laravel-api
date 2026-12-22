<?php

declare(strict_types=1);

use App\Modules\World\Models\World;
use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('worlds')) {
            Schema::create('worlds', function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('name', 120);
                $table->string('display_name', 160);
                $table->string('slug', 64)->unique();
                $table->string('genre', 64)->default('medieval_fantasy');
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('default_locale', 16)->default('en');
                $table->text('localization_tone_prompt')->nullable();
                $table->string('default_actor_label', 64)->default('無名旅人');
                $table->string('default_actor_label_en', 64)->default('Nameless Traveler');
                $table->string('default_origin_label', 64)->default('旅人');
                $table->string('default_origin_label_en', 64)->default('Traveler');
                $table->string('default_room_id', 64)->default('tavern-1');
                $table->json('genre_rules');
                $table->json('calendar_config');
                $table->json('races');
                $table->json('occupation_baselines');
                $table->json('starting_character_policy');
                $table->json('visual_pipeline');
                $table->timestamps();

                $table->index(['is_active', 'id'], 'idx_worlds_active_id');
            });
        }

        (new WorldPackSeeder)->run();

        $this->addWorldIdColumn('rooms', 'id', ['world_id', 'id'], 'idx_rooms_world_id');
        $this->addWorldIdColumn('npcs', 'id', ['world_id', 'home_location', 'mobility'], 'idx_npcs_world_loc_mob');
        $this->addWorldIdColumn('room_npcs', 'room_id', ['world_id', 'room_id', 'location', 'is_active'], 'idx_room_npcs_world_room_loc');
        $this->addWorldIdColumn('player_characters', 'user_sub', ['user_sub', 'world_id', 'is_active'], 'idx_player_characters_user_world_active');
        $this->addWorldIdColumn('chat_messages', 'id', ['world_id', 'room_id', 'id'], 'idx_chat_messages_world_room_id');
        $this->addWorldIdColumn('npc_character_knowledge', 'id', ['world_id', 'npc_id', 'target_character_id', 'learned_star_timestamp'], 'idx_npc_knowledge_world_npc_target_star');
        $this->addWorldIdColumn('npc_avatars', 'id', ['world_id', 'npc_id', 'effective_star_timestamp'], 'idx_npc_avatars_world_npc_star');
        $this->addWorldIdColumn('calendars', 'id', ['world_id', 'is_canonical'], 'idx_calendars_world_canonical');
        $this->addWorldIdColumn('regions', 'id', ['world_id', 'id'], 'idx_regions_world_id');

        // Align default seeded NPC portraits with Realistic Medieval Photography (§3.4)
        // and enrich personality_profile with canonical 6 dimensions (§3.3) while keeping legacy keys.
        $now = now('UTC');
        if (Schema::hasTable('npcs')) {
            $innkeeperSeed = 'realistic medieval photograph portrait of a warm-hearted human female tavern innkeeper in her thirties, chestnut hair tied back, warm amber eyes, linen apron over practical medieval dress, soft candlelight';
            $knightSeed = 'realistic medieval photograph portrait of a stoic half-elf male wandering swordsman, softly pointed ears, dark tousled hair, sharp grey eyes, deep blue wool traveling cloak over worn leather armor, rune-etched longsword hilt visible';

            $innkeeper = DB::table('npcs')->where('id', 'npc-innkeeper')->first();
            if ($innkeeper !== null) {
                $profile = json_decode((string) ($innkeeper->personality_profile ?? '{}'), true) ?: [];
                $profile = array_merge([
                    'courage' => 55,
                    'suspicion' => 40,
                    'proactivity' => 75,
                    'altruism' => 85,
                    'extroversion' => 90,
                    'directness' => 65,
                ], $profile);

                DB::table('npcs')->where('id', 'npc-innkeeper')->update([
                    'appearance_seed_prompt' => $innkeeperSeed,
                    'personality_profile' => json_encode($profile, JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ]);
            }

            $knight = DB::table('npcs')->where('id', 'npc-knight')->first();
            if ($knight !== null) {
                $profile = json_decode((string) ($knight->personality_profile ?? '{}'), true) ?: [];
                $profile = array_merge([
                    'courage' => 85,
                    'suspicion' => 85,
                    'proactivity' => 60,
                    'altruism' => 70,
                    'extroversion' => 35,
                    'directness' => 75,
                ], $profile);

                DB::table('npcs')->where('id', 'npc-knight')->update([
                    'appearance_seed_prompt' => $knightSeed,
                    'personality_profile' => json_encode($profile, JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ]);
            }
        }

        if (Schema::hasTable('npc_avatars')) {
            DB::table('npc_avatars')->where('id', '01JFAVATAR0000000000000001')->update([
                'visual_prompt' => 'realistic medieval photograph portrait of a warm-hearted human female tavern innkeeper in her thirties, chestnut hair tied back, linen apron',
            ]);
            DB::table('npc_avatars')->where('id', '01JFAVATAR0000000000000002')->update([
                'visual_prompt' => 'realistic medieval photograph portrait of a stoic half-elf male wandering swordsman, deep blue wool traveling cloak, rune-etched longsword',
            ]);
        }
    }

    public function down(): void
    {
        $this->dropWorldIdColumn('regions', 'idx_regions_world_id');
        $this->dropWorldIdColumn('calendars', 'idx_calendars_world_canonical');
        $this->dropWorldIdColumn('npc_avatars', 'idx_npc_avatars_world_npc_star');
        $this->dropWorldIdColumn('npc_character_knowledge', 'idx_npc_knowledge_world_npc_target_star');
        $this->dropWorldIdColumn('chat_messages', 'idx_chat_messages_world_room_id');
        $this->dropWorldIdColumn('player_characters', 'idx_player_characters_user_world_active');
        $this->dropWorldIdColumn('room_npcs', 'idx_room_npcs_world_room_loc');
        $this->dropWorldIdColumn('npcs', 'idx_npcs_world_loc_mob');
        $this->dropWorldIdColumn('rooms', 'idx_rooms_world_id');

        Schema::dropIfExists('worlds');
    }

    /**
     * @param  list<string>  $indexCols
     */
    private function addWorldIdColumn(string $tableName, string $afterColumn, array $indexCols, string $indexName): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        if (! Schema::hasColumn($tableName, 'world_id')) {
            Schema::table($tableName, function (Blueprint $table) use ($afterColumn, $indexCols, $indexName): void {
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID)->after($afterColumn);
                $table->index($indexCols, $indexName);
            });
        }

        DB::table($tableName)
            ->whereNull('world_id')
            ->orWhere('world_id', '')
            ->update(['world_id' => World::DEFAULT_WORLD_ID]);
    }

    private function dropWorldIdColumn(string $tableName, string $indexName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'world_id')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
            $table->dropIndex($indexName);
            $table->dropColumn('world_id');
        });
    }
};
