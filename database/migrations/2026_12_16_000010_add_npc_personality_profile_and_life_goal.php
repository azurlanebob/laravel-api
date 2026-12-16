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
                if (! Schema::hasColumn('npcs', 'life_goal')) {
                    $table->string('life_goal', 255)->nullable()->after('speaking_style');
                }
                if (! Schema::hasColumn('npcs', 'personality_profile')) {
                    $table->json('personality_profile')->nullable()->after('life_goal');
                }
            });

            $now = now('UTC');
            $defaults = [
                [
                    'id' => 'npc-innkeeper',
                    'name' => '老闆娘・艾琳',
                    'race' => '人類',
                    'rpg_class' => '酒館掌櫃',
                    'persona_prompt' => '熱情爽朗的港邊酒館老闆娘，總會關心旅人冷暖並提供熱湯。',
                    'speaking_style' => '親切自然、偶爾帶點打趣',
                    'life_goal' => '把星錨酒館經營成港邊最溫暖的旅人避風港，收集各地冒險故事與食譜',
                    'personality_profile' => json_encode([
                        'suspicion_level' => 40,
                        'directness' => 65,
                        'warmth' => 90,
                        'curiosity' => 75,
                        'traits' => ['世故圓融', '熱情好客', '愛聽故事'],
                    ], JSON_UNESCAPED_UNICODE),
                ],
                [
                    'id' => 'npc-knight',
                    'name' => '流浪劍士・雷恩',
                    'race' => '半精靈',
                    'rpg_class' => '符文劍士',
                    'persona_prompt' => '冷靜敏銳的流浪劍士，話不多但觀察力極強，對天氣與異象格外警覺。',
                    'speaking_style' => '簡短沉穩、略帶防備',
                    'life_goal' => '追尋失落的符文劍術傳承並守護無辜旅人免受暗影侵擾',
                    'personality_profile' => json_encode([
                        'suspicion_level' => 85,
                        'directness' => 75,
                        'warmth' => 35,
                        'curiosity' => 55,
                        'traits' => ['高度戒備', '觀察入微', '重諾守信'],
                    ], JSON_UNESCAPED_UNICODE),
                ],
            ];

            foreach ($defaults as $npc) {
                $existing = DB::table('npcs')->where('id', $npc['id'])->first();
                if ($existing === null) {
                    DB::table('npcs')->insert(array_merge($npc, [
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                } else {
                    DB::table('npcs')->where('id', $npc['id'])->update([
                        'life_goal' => $existing->life_goal ?? $npc['life_goal'],
                        'personality_profile' => $existing->personality_profile ?? $npc['personality_profile'],
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                if (Schema::hasColumn('npcs', 'personality_profile')) {
                    $cols[] = 'personality_profile';
                }
                if (Schema::hasColumn('npcs', 'life_goal')) {
                    $cols[] = 'life_goal';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
