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
                if (! Schema::hasColumn('npcs', 'outward_demeanor')) {
                    $table->text('outward_demeanor')->nullable()->after('speaking_style');
                }
                if (! Schema::hasColumn('npcs', 'inner_motivation')) {
                    $table->text('inner_motivation')->nullable()->after('outward_demeanor');
                }
            });

            $now = now('UTC');
            $seedProfiles = [
                'npc-innkeeper' => [
                    'outward_demeanor' => '總是微笑擦拭酒杯、語氣熱情地招呼客人，眼神卻悄悄打量對方的衣著與來意',
                    'inner_motivation' => '維持港邊酒館的情報樞紐地位，守護熟客並為自己留一條退路',
                ],
                'npc-knight' => [
                    'outward_demeanor' => '常抱臂靠坐在角落陰影處，眼神微眯、手指隨時輕按在劍柄上',
                    'inner_motivation' => '追查符文劍術失落線索與暗影滲透跡象，對陌生強者保持高度警戒',
                ],
            ];

            foreach ($seedProfiles as $npcId => $fields) {
                $existing = DB::table('npcs')->where('id', $npcId)->first();
                if ($existing === null) {
                    continue;
                }
                $updates = [];
                if (trim((string) ($existing->outward_demeanor ?? '')) === '') {
                    $updates['outward_demeanor'] = $fields['outward_demeanor'];
                }
                if (trim((string) ($existing->inner_motivation ?? '')) === '') {
                    $updates['inner_motivation'] = $fields['inner_motivation'];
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
                foreach (['outward_demeanor', 'inner_motivation'] as $col) {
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
