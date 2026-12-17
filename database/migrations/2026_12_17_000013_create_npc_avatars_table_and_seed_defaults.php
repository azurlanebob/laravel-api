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
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'appearance_seed_prompt')) {
                    $table->text('appearance_seed_prompt')->nullable()->after('appearance_summary');
                }
                if (! Schema::hasColumn('npcs', 'visual_seed')) {
                    $table->bigInteger('visual_seed')->nullable()->after('appearance_seed_prompt');
                }
            });

            $now = now('UTC');
            $seedDefaults = [
                'npc-innkeeper' => [
                    'avatar_url' => 'https://cdn.azurlane.uk/npcs/npc-innkeeper/0_initial.jpg',
                    'appearance_seed_prompt' => 'medieval fantasy portrait of a warm-hearted human female tavern innkeeper in her thirties, chestnut hair tied back, warm amber eyes, linen apron over practical tavern dress, soft candlelight, painterly oil RPG character portrait',
                    'visual_seed' => 101101,
                ],
                'npc-knight' => [
                    'avatar_url' => 'https://cdn.azurlane.uk/npcs/npc-knight/0_initial.jpg',
                    'appearance_seed_prompt' => 'medieval fantasy portrait of a stoic half-elf male wandering swordsman, slightly pointed ears, dark tousled hair, sharp grey eyes, deep blue traveling cloak over leather armor, rune-etched longsword hilt visible, moody painterly oil RPG character portrait',
                    'visual_seed' => 202202,
                ],
            ];

            foreach ($seedDefaults as $npcId => $attrs) {
                $existing = DB::table('npcs')->where('id', $npcId)->first();
                if ($existing !== null) {
                    DB::table('npcs')->where('id', $npcId)->update([
                        'avatar_url' => $attrs['avatar_url'],
                        'appearance_seed_prompt' => $existing->appearance_seed_prompt ?: $attrs['appearance_seed_prompt'],
                        'visual_seed' => $existing->visual_seed ?: $attrs['visual_seed'],
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        if (! Schema::hasTable('npc_avatars')) {
            Schema::create('npc_avatars', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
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
            });

            $now = now('UTC');
            $baselineStarTime = json_encode([
                'year' => 0,
                'month' => 1,
                'day' => 1,
                'hour' => 0,
                'minute' => 0,
            ], JSON_UNESCAPED_UNICODE);

            DB::table('npc_avatars')->insertOrIgnore([
                [
                    'id' => '01JFAVATAR0000000000000001',
                    'npc_id' => 'npc-innkeeper',
                    'effective_star_time' => $baselineStarTime,
                    'effective_star_timestamp' => 0,
                    'image_url' => 'https://cdn.azurlane.uk/npcs/npc-innkeeper/0_initial.jpg',
                    'visual_prompt' => 'medieval fantasy portrait of a warm-hearted human female tavern innkeeper in her thirties, chestnut hair tied back, linen apron',
                    'appearance_delta' => 'Initial baseline appearance',
                    'trigger_reason' => 'initial_spawn',
                    'source_message_id' => null,
                    'created_at' => $now,
                ],
                [
                    'id' => '01JFAVATAR0000000000000002',
                    'npc_id' => 'npc-knight',
                    'effective_star_time' => $baselineStarTime,
                    'effective_star_timestamp' => 0,
                    'image_url' => 'https://cdn.azurlane.uk/npcs/npc-knight/0_initial.jpg',
                    'visual_prompt' => 'medieval fantasy portrait of a stoic half-elf male wandering swordsman, deep blue traveling cloak, rune-etched longsword',
                    'appearance_delta' => 'Initial baseline appearance',
                    'trigger_reason' => 'initial_spawn',
                    'source_message_id' => null,
                    'created_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('npc_avatars');

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                if (Schema::hasColumn('npcs', 'visual_seed')) {
                    $cols[] = 'visual_seed';
                }
                if (Schema::hasColumn('npcs', 'appearance_seed_prompt')) {
                    $cols[] = 'appearance_seed_prompt';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
