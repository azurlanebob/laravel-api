<?php

declare(strict_types=1);

use Database\Seeders\WorldPackSeeder;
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
                if (! Schema::hasColumn('npcs', 'gender')) {
                    $table->string('gender', 32)->nullable()->after('race');
                }
                if (! Schema::hasColumn('npcs', 'body_type')) {
                    $table->string('body_type', 32)->nullable()->after('gender');
                }
                if (! Schema::hasColumn('npcs', 'size_tier')) {
                    $table->string('size_tier', 16)->default('medium')->after('body_type');
                }
                if (! Schema::hasColumn('npcs', 'base_allure')) {
                    $table->unsignedSmallInteger('base_allure')->nullable()->after('suspicion_level');
                }
                if (! Schema::hasColumn('npcs', 'base_presence')) {
                    $table->unsignedSmallInteger('base_presence')->nullable()->after('base_allure');
                }
                if (! Schema::hasColumn('npcs', 'base_threat')) {
                    $table->unsignedSmallInteger('base_threat')->nullable()->after('base_presence');
                }
            });

            $now = now('UTC');
            $seedProfiles = [
                'npc-innkeeper' => [
                    'gender' => '女性',
                    'body_type' => 'average',
                    'size_tier' => 'medium',
                    'base_allure' => 64,
                    'base_presence' => 58,
                    'base_threat' => 25,
                ],
                'npc-knight' => [
                    'gender' => '男性',
                    'body_type' => 'athletic',
                    'size_tier' => 'medium',
                    'base_allure' => 52,
                    'base_presence' => 75,
                    'base_threat' => 78,
                ],
            ];

            foreach ($seedProfiles as $npcId => $fields) {
                $existing = DB::table('npcs')->where('id', $npcId)->first();
                if ($existing === null) {
                    continue;
                }
                $updates = [];
                foreach (['gender', 'body_type', 'size_tier'] as $strCol) {
                    if (trim((string) ($existing->{$strCol} ?? '')) === '') {
                        $updates[$strCol] = $fields[$strCol];
                    }
                }
                foreach (['base_allure', 'base_presence', 'base_threat'] as $intCol) {
                    if ($existing->{$intCol} === null) {
                        $updates[$intCol] = $fields[$intCol];
                    }
                }
                if ($updates !== []) {
                    $updates['updated_at'] = $now;
                    DB::table('npcs')->where('id', $npcId)->update($updates);
                }
            }
        }

        if (Schema::hasTable('worlds')) {
            (new WorldPackSeeder)->run();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                foreach (['gender', 'body_type', 'size_tier', 'base_allure', 'base_presence', 'base_threat'] as $col) {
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
};
