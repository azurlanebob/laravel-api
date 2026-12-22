<?php

declare(strict_types=1);

use App\Modules\World\Models\World;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'short_term_goal')) {
                    $table->string('short_term_goal', 255)->nullable()->after('life_goal');
                }
                if (! Schema::hasColumn('npcs', 'surface_persona')) {
                    $table->string('surface_persona', 120)->nullable()->after('personality_profile');
                }
                if (! Schema::hasColumn('npcs', 'anomalies')) {
                    $table->json('anomalies')->nullable()->after('surface_persona');
                }
            });

            $this->backfillNpcProfiles();
        }

        if (Schema::hasTable('npc_character_knowledge')) {
            Schema::table('npc_character_knowledge', function (Blueprint $table): void {
                if (! Schema::hasColumn('npc_character_knowledge', 'visibility')) {
                    $table->string('visibility', 16)->default('character')->after('target_character_id');
                    $table->index(
                        ['world_id', 'npc_id', 'visibility', 'learned_star_timestamp'],
                        'idx_npc_knowledge_world_npc_vis_star',
                    );
                }
            });
        }

        if (! Schema::hasTable('npc_player_relationships')) {
            Schema::create('npc_player_relationships', function (Blueprint $table): void {
                $table->string('id', 26)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('npc_id', 64);
                $table->string('target_character_id', 26);
                $table->string('acquaintance_status', 32)->default('stranger');
                $table->integer('affinity')->default(0);
                $table->json('impression_tags')->nullable();
                $table->json('recent_thoughts')->nullable();
                $table->bigInteger('last_interaction_star_timestamp')->default(0);
                $table->timestamps();

                $table->unique(
                    ['world_id', 'npc_id', 'target_character_id'],
                    'uq_npc_rel_world_npc_char',
                );
                $table->index(['world_id', 'target_character_id'], 'idx_npc_rel_world_char');
            });
        }

        if (! Schema::hasTable('npc_memory_summaries')) {
            Schema::create('npc_memory_summaries', function (Blueprint $table): void {
                $table->string('id', 26)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('npc_id', 64);
                $table->string('target_character_id', 26);
                $table->text('summary')->nullable();
                $table->json('recent_events')->nullable();
                $table->unsignedTinyInteger('recent_window_size')->default(8);
                $table->string('summarized_up_to_message_id', 26)->nullable();
                $table->bigInteger('summarized_up_to_star_timestamp')->default(0);
                $table->timestamps();

                $table->unique(
                    ['world_id', 'npc_id', 'target_character_id'],
                    'uq_npc_mem_world_npc_char',
                );
                $table->index(['world_id', 'npc_id'], 'idx_npc_mem_world_npc');
            });
        }

        if (Schema::hasTable('worlds')) {
            $medieval = DB::table('worlds')->where('id', World::DEFAULT_WORLD_ID)->first();
            if ($medieval !== null) {
                $baselines = json_decode((string) ($medieval->occupation_baselines ?? '{}'), true);
                if (is_array($baselines) && ! isset($baselines['farmer'])) {
                    $baselines['farmer'] = [
                        'key' => 'farmer',
                        'label' => '農夫',
                        'translations' => ['en' => 'Farmer', 'zh-TW' => '農夫', 'zh-CN' => '农夫', 'ja' => '農夫'],
                        'dimensions' => [
                            'courage' => [30, 60],
                            'suspicion' => [35, 65],
                            'proactivity' => [40, 70],
                            'altruism' => [50, 85],
                            'extroversion' => [40, 70],
                            'directness' => [55, 85],
                        ],
                    ];
                    DB::table('worlds')->where('id', World::DEFAULT_WORLD_ID)->update([
                        'occupation_baselines' => json_encode($baselines, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now('UTC'),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('npc_memory_summaries');
        Schema::dropIfExists('npc_player_relationships');

        if (Schema::hasTable('npc_character_knowledge') && Schema::hasColumn('npc_character_knowledge', 'visibility')) {
            Schema::table('npc_character_knowledge', function (Blueprint $table): void {
                $table->dropIndex('idx_npc_knowledge_world_npc_vis_star');
                $table->dropColumn('visibility');
            });
        }

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                foreach (['anomalies', 'surface_persona', 'short_term_goal'] as $col) {
                    if (Schema::hasColumn('npcs', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }

    /**
     * Backfill legacy 4-dimension personality profiles to canonical 6-dimension profiles
     * while preserving legacy keys and keeping npcs.surface_persona synchronized.
     */
    private function backfillNpcProfiles(): void
    {
        $now = now('UTC');
        $rows = DB::table('npcs')->select(['id', 'personality_profile', 'surface_persona'])->get();

        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row->personality_profile ?? '{}'), true);
            $profile = is_array($decoded) ? $decoded : [];

            $suspicion = array_key_exists('suspicion', $profile)
                ? (int) $profile['suspicion']
                : (array_key_exists('suspicion_level', $profile) ? (int) $profile['suspicion_level'] : 50);
            $warmth = array_key_exists('warmth', $profile) ? (int) $profile['warmth'] : 50;
            $curiosity = array_key_exists('curiosity', $profile) ? (int) $profile['curiosity'] : 50;
            $directness = array_key_exists('directness', $profile) ? (int) $profile['directness'] : 60;

            $profile['courage'] = array_key_exists('courage', $profile) ? (int) $profile['courage'] : 50;
            $profile['suspicion'] = $suspicion;
            $profile['suspicion_level'] = array_key_exists('suspicion_level', $profile) ? (int) $profile['suspicion_level'] : $suspicion;
            $profile['proactivity'] = array_key_exists('proactivity', $profile) ? (int) $profile['proactivity'] : $curiosity;
            $profile['altruism'] = array_key_exists('altruism', $profile) ? (int) $profile['altruism'] : $warmth;
            $profile['extroversion'] = array_key_exists('extroversion', $profile) ? (int) $profile['extroversion'] : $warmth;
            $profile['directness'] = $directness;

            $surface = trim((string) ($row->surface_persona ?? $profile['surface_persona'] ?? ''));
            if ($directness < 40 && $surface === '') {
                $surface = '面具圓滑、言詞保留';
            }
            if ($surface !== '') {
                $profile['surface_persona'] = $surface;
            }

            DB::table('npcs')->where('id', $row->id)->update([
                'personality_profile' => json_encode($profile, JSON_UNESCAPED_UNICODE),
                'surface_persona' => $surface !== '' ? $surface : null,
                'updated_at' => $now,
            ]);
        }
    }
};
