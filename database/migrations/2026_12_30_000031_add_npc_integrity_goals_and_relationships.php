<?php

declare(strict_types=1);

use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'current_activity')) {
                    $table->string('current_activity', 255)->nullable()->after('life_goal');
                }
                if (! Schema::hasColumn('npcs', 'activity_state')) {
                    $table->string('activity_state', 255)->nullable()->after('short_term_goal');
                }
                if (! Schema::hasColumn('npcs', 'companion_tier')) {
                    $table->string('companion_tier', 32)->nullable()->after('mobility');
                }
                if (! Schema::hasColumn('npcs', 'companion_purpose')) {
                    $table->string('companion_purpose', 255)->nullable()->after('companion_tier');
                }
            });

            $this->backfillNpcIntegrityAndActivities();
        }

        if (Schema::hasTable('npc_player_relationships')) {
            if (Schema::hasIndex('npc_player_relationships', 'uq_npc_rel_world_npc_char')) {
                try {
                    Schema::table('npc_player_relationships', function (Blueprint $table): void {
                        $table->dropUnique('uq_npc_rel_world_npc_char');
                    });
                } catch (\Throwable) {
                    // Already dropped or absent.
                }
            }

            Schema::table('npc_player_relationships', function (Blueprint $table): void {
                if (! Schema::hasColumn('npc_player_relationships', 'target_type')) {
                    $table->string('target_type', 16)->default('character')->after('npc_id');
                }
                if (Schema::hasColumn('npc_player_relationships', 'target_character_id')) {
                    $table->string('target_character_id', 64)->change();
                }
                if (! Schema::hasColumn('npc_player_relationships', 'trust')) {
                    $table->integer('trust')->default(0)->after('affinity');
                }
                if (! Schema::hasColumn('npc_player_relationships', 'evaluation_summary')) {
                    $table->string('evaluation_summary', 500)->nullable()->after('trust');
                }
                if (! Schema::hasColumn('npc_player_relationships', 'short_term_agenda')) {
                    $table->text('short_term_agenda')->nullable()->after('evaluation_summary');
                }
                if (! Schema::hasColumn('npc_player_relationships', 'pending_hook')) {
                    $table->string('pending_hook', 500)->nullable()->after('short_term_agenda');
                }
                if (! Schema::hasColumn('npc_player_relationships', 'pending_debt')) {
                    $table->bigInteger('pending_debt')->default(0)->after('pending_hook');
                }
                if (! Schema::hasColumn('npc_player_relationships', 'pending_debt_currency_id')) {
                    $table->string('pending_debt_currency_id', 64)->nullable()->after('pending_debt');
                }
            });

            if (! Schema::hasIndex('npc_player_relationships', 'uq_npc_rel_world_npc_type_target')) {
                try {
                    Schema::table('npc_player_relationships', function (Blueprint $table): void {
                        $table->unique(
                            ['world_id', 'npc_id', 'target_type', 'target_character_id'],
                            'uq_npc_rel_world_npc_type_target',
                        );
                    });
                } catch (\Throwable) {
                    // Index already exists.
                }
            }
        }

        if (Schema::hasTable('worlds')) {
            (new WorldPackSeeder)->run();
            try {
                Cache::forget('worldpack:world_medieval');
                if (config('cache.default') === 'redis') {
                    Redis::connection('cache')->del('worldpack:world_medieval');
                }
            } catch (\Throwable) {
                // Ignore cache invalidation errors during offline/test migrations.
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npc_player_relationships')) {
            if (Schema::hasIndex('npc_player_relationships', 'uq_npc_rel_world_npc_type_target')) {
                Schema::table('npc_player_relationships', function (Blueprint $table): void {
                    $table->dropUnique('uq_npc_rel_world_npc_type_target');
                });
            }

            Schema::table('npc_player_relationships', function (Blueprint $table): void {
                $cols = [];
                foreach ([
                    'target_type',
                    'trust',
                    'evaluation_summary',
                    'short_term_agenda',
                    'pending_hook',
                    'pending_debt',
                    'pending_debt_currency_id',
                ] as $col) {
                    if (Schema::hasColumn('npc_player_relationships', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                foreach (['current_activity', 'activity_state', 'companion_tier', 'companion_purpose'] as $col) {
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

    private function backfillNpcIntegrityAndActivities(): void
    {
        $now = now('UTC');
        $rows = DB::table('npcs')
            ->select(['id', 'rpg_class', 'personality_profile', 'current_activity', 'activity_state'])
            ->get();

        $residentActivities = [
            'npc-innkeeper' => [
                'current_activity' => '擦拭橡木吧台與酒杯，為傍晚登門的旅人準備熱麥酒與燉湯',
                'activity_state' => 'standing behind the oak bar counter wiping tankards while keeping an eye on the hearth',
                'integrity' => 82,
            ],
            'npc-knight' => [
                'current_activity' => '在酒館角落擦拭劍鞘並留意港區往來旅人與異常風聲',
                'activity_state' => 'seated quietly at a shadowed corner table with one hand resting near his sheathed longsword',
                'integrity' => 90,
            ],
        ];

        foreach ($rows as $row) {
            $profile = json_decode((string) ($row->personality_profile ?? '{}'), true);
            if (! is_array($profile)) {
                $profile = [];
            }

            $updates = [];
            if (! array_key_exists('integrity', $profile)) {
                $integrity = $residentActivities[$row->id]['integrity'] ?? $this->defaultIntegrityForClass((string) ($row->rpg_class ?? ''));
                $profile['integrity'] = $integrity;
                $updates['personality_profile'] = json_encode($profile, JSON_UNESCAPED_UNICODE);
            }

            if (isset($residentActivities[$row->id])) {
                if (trim((string) ($row->current_activity ?? '')) === '') {
                    $updates['current_activity'] = $residentActivities[$row->id]['current_activity'];
                }
                if (trim((string) ($row->activity_state ?? '')) === '') {
                    $updates['activity_state'] = $residentActivities[$row->id]['activity_state'];
                }
            }

            if ($updates !== []) {
                $updates['updated_at'] = $now;
                DB::table('npcs')->where('id', $row->id)->update($updates);
            }
        }
    }

    private function defaultIntegrityForClass(string $rpgClass): int
    {
        $lower = mb_strtolower(trim($rpgClass));

        return match (true) {
            str_contains($lower, '盜賊') || str_contains($lower, 'thief') || str_contains($lower, '扒手') => 24,
            str_contains($lower, '拾荒') || str_contains($lower, 'scavenger') => 35,
            str_contains($lower, '商人') || str_contains($lower, 'merchant') => 50,
            str_contains($lower, '守衛') || str_contains($lower, 'guard') || str_contains($lower, '劍士') || str_contains($lower, 'swordsman') => 80,
            str_contains($lower, '鐵匠') || str_contains($lower, 'blacksmith') || str_contains($lower, '掌櫃') || str_contains($lower, 'innkeeper') || str_contains($lower, '農夫') || str_contains($lower, 'farmer') => 76,
            default => 60,
        };
    }
};
