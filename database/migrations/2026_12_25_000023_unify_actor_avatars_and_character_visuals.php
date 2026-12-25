<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('player_characters')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                if (! Schema::hasColumn('player_characters', 'appearance_seed_prompt')) {
                    $table->text('appearance_seed_prompt')->nullable()->after('appearance_template');
                }
                if (! Schema::hasColumn('player_characters', 'visual_seed')) {
                    $table->bigInteger('visual_seed')->nullable()->after('appearance_seed_prompt');
                }
                if (! Schema::hasColumn('player_characters', 'avatar_url')) {
                    $table->string('avatar_url', 1024)->nullable()->after('visual_seed');
                }
            });
        }

        if (! Schema::hasTable('actor_avatars')) {
            Schema::create('actor_avatars', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
                $table->string('world_id', 64)->default('world_medieval');
                $table->string('actor_type', 24)->default('npc');
                $table->string('actor_id', 64);
                $table->json('effective_star_time')->nullable();
                $table->bigInteger('effective_star_timestamp')->default(0);
                $table->string('image_url', 1024);
                $table->text('visual_prompt')->nullable();
                $table->string('appearance_delta', 255)->nullable();
                $table->string('trigger_reason', 32)->default('initial_spawn');
                $table->string('source_message_id', 32)->nullable();
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index(['actor_type', 'actor_id', 'effective_star_timestamp', 'id'], 'idx_actor_avatars_actor_star_ts');
                $table->index(['world_id', 'actor_type', 'actor_id', 'effective_star_timestamp'], 'idx_actor_avatars_world_actor_star');
            });
        }

        if (Schema::hasTable('npc_avatars')) {
            $hasWorldId = Schema::hasColumn('npc_avatars', 'world_id');
            $rows = DB::table('npc_avatars')->orderBy('id')->get();
            foreach ($rows as $row) {
                DB::table('actor_avatars')->insertOrIgnore([
                    'id' => (string) $row->id,
                    'world_id' => $hasWorldId && ! empty($row->world_id) ? (string) $row->world_id : 'world_medieval',
                    'actor_type' => 'npc',
                    'actor_id' => (string) $row->npc_id,
                    'effective_star_time' => $row->effective_star_time,
                    'effective_star_timestamp' => (int) ($row->effective_star_timestamp ?? 0),
                    'image_url' => (string) $row->image_url,
                    'visual_prompt' => $row->visual_prompt,
                    'appearance_delta' => $row->appearance_delta,
                    'trigger_reason' => (string) ($row->trigger_reason ?: 'initial_spawn'),
                    'source_message_id' => $row->source_message_id,
                    'created_at' => $row->created_at ?? now('UTC'),
                ]);
            }

            Schema::dropIfExists('npc_avatars');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('npc_avatars')) {
            Schema::create('npc_avatars', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
                $table->string('world_id', 64)->default('world_medieval');
                $table->string('npc_id', 64);
                $table->json('effective_star_time')->nullable();
                $table->bigInteger('effective_star_timestamp')->default(0);
                $table->string('image_url', 1024);
                $table->text('visual_prompt')->nullable();
                $table->string('appearance_delta', 255)->nullable();
                $table->string('trigger_reason', 32)->default('initial_spawn');
                $table->string('source_message_id', 32)->nullable();
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index(['npc_id', 'effective_star_timestamp', 'id'], 'idx_npc_avatars_npc_star_ts');
                $table->index(['world_id', 'npc_id', 'effective_star_timestamp'], 'idx_npc_avatars_world_npc_star');
            });

            if (Schema::hasTable('actor_avatars')) {
                $rows = DB::table('actor_avatars')->where('actor_type', 'npc')->orderBy('id')->get();
                foreach ($rows as $row) {
                    DB::table('npc_avatars')->insertOrIgnore([
                        'id' => (string) $row->id,
                        'world_id' => (string) ($row->world_id ?: 'world_medieval'),
                        'npc_id' => (string) $row->actor_id,
                        'effective_star_time' => $row->effective_star_time,
                        'effective_star_timestamp' => (int) ($row->effective_star_timestamp ?? 0),
                        'image_url' => (string) $row->image_url,
                        'visual_prompt' => $row->visual_prompt,
                        'appearance_delta' => $row->appearance_delta,
                        'trigger_reason' => (string) ($row->trigger_reason ?: 'initial_spawn'),
                        'source_message_id' => $row->source_message_id,
                        'created_at' => $row->created_at ?? now('UTC'),
                    ]);
                }
            }
        }

        Schema::dropIfExists('actor_avatars');

        if (Schema::hasTable('player_characters')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                $cols = [];
                foreach (['avatar_url', 'visual_seed', 'appearance_seed_prompt'] as $col) {
                    if (Schema::hasColumn('player_characters', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
