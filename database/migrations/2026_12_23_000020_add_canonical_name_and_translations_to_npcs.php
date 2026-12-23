<?php

declare(strict_types=1);

use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Redis;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'canonical_name')) {
                    $table->string('canonical_name', 160)->nullable()->after('name');
                }
                if (! Schema::hasColumn('npcs', 'translations')) {
                    $table->json('translations')->nullable()->after('canonical_name');
                }
            });

            $now = now('UTC');
            $presets = [
                'npc-innkeeper' => [
                    'canonical_name' => 'Innkeeper · Irene',
                    'translations' => [
                        'en' => 'Innkeeper · Irene',
                        'zh-TW' => '老闆娘・艾琳',
                        'zh-CN' => '老板娘・艾琳',
                        'ja' => '女将・アイリーン',
                        'ko' => '여주인 · 아이린',
                        'es' => 'Posadera · Irene',
                        'pt-BR' => 'Estalajadeira · Irene',
                        'fr' => 'Aubergiste · Irène',
                        'de' => 'Wirtin · Irene',
                        'ru' => 'Хозяйка · Ирен',
                        'id' => 'Pemilik Kedai · Irene',
                    ],
                ],
                'npc-knight' => [
                    'canonical_name' => 'Wandering Blade · Raine',
                    'translations' => [
                        'en' => 'Wandering Blade · Raine',
                        'zh-TW' => '流浪劍士・雷恩',
                        'zh-CN' => '流浪剑士・雷恩',
                        'ja' => '流浪の剣士・レイン',
                        'ko' => '방랑 검사 · 레인',
                        'es' => 'Espadachín Errante · Raine',
                        'pt-BR' => 'Espadachim Errante · Raine',
                        'fr' => 'Épéiste Errant · Raine',
                        'de' => 'Wandernder Schwertkämpfer · Raine',
                        'ru' => 'Странствующий мечник · Рейн',
                        'id' => 'Pendekar Pengembara · Raine',
                    ],
                ],
            ];

            foreach ($presets as $npcId => $data) {
                if (DB::table('npcs')->where('id', $npcId)->exists()) {
                    DB::table('npcs')->where('id', $npcId)->update([
                        'canonical_name' => $data['canonical_name'],
                        'translations' => json_encode($data['translations'], JSON_UNESCAPED_UNICODE),
                        'updated_at' => $now,
                    ]);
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
            } catch (Throwable) {
                // Ignore cache invalidation errors during offline/test migrations.
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                foreach (['translations', 'canonical_name'] as $col) {
                    if (Schema::hasColumn('npcs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
