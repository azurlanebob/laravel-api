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
        Schema::create('calendars', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('name', 120);
            $table->string('era_label', 64);
            $table->integer('year_offset')->default(0);
            $table->boolean('is_canonical')->default(false);
            $table->timestamps();
        });

        Schema::create('regions', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('name', 120);
            $table->string('default_calendar_id', 64)->default('star');
            $table->json('climate_profile')->nullable();
            $table->timestamps();
        });

        $now = now('UTC');
        DB::table('calendars')->insertOrIgnore([
            [
                'id' => 'star',
                'name' => '星歷',
                'era_label' => '星歷',
                'year_offset' => 0,
                'is_canonical' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'orion',
                'name' => '奧瑞恩王國曆',
                'era_label' => '奧瑞恩曆',
                'year_offset' => -1000,
                'is_canonical' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('regions')->insertOrIgnore([
            [
                'id' => 'region-port',
                'name' => '港邊王領',
                'default_calendar_id' => 'orion',
                'climate_profile' => json_encode(['base_climate' => '海洋溫帶', 'notes' => '四季分明，海風微涼'], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'region-forest',
                'name' => '迷霧精靈領',
                'default_calendar_id' => 'star',
                'climate_profile' => json_encode(['base_climate' => '古林濕潤', 'notes' => '林霧常駐，魔力微粒濃郁'], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'region-capital',
                'name' => '奧瑞恩王都',
                'default_calendar_id' => 'orion',
                'climate_profile' => json_encode(['base_climate' => '大陸溫帶', 'notes' => '冬寒夏暖，星象清晰'], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::table('rooms', function (Blueprint $table): void {
            $table->string('region_id', 64)->default('region-port')->after('title');
            $table->string('calendar_id', 64)->default('orion')->after('region_id');
            $table->integer('game_year')->default(1100)->after('time_of_day');
            $table->unsignedTinyInteger('game_month')->default(1)->after('game_year');
            $table->unsignedTinyInteger('game_day')->default(1)->after('game_month');
            $table->unsignedTinyInteger('game_hour')->default(18)->after('game_day');
            $table->unsignedTinyInteger('game_minute')->default(30)->after('game_hour');
        });

        DB::table('rooms')->insertOrIgnore([
            [
                'id' => 'tavern-1',
                'title' => '港邊酒館・星錨廳',
                'region_id' => 'region-port',
                'calendar_id' => 'orion',
                'location' => '港邊酒館',
                'weather' => '晴朗微風',
                'time_of_day' => '黃昏',
                'game_year' => 1100,
                'game_month' => 1,
                'game_day' => 1,
                'game_hour' => 18,
                'game_minute' => 30,
                'atmosphere' => '溫暖熱鬧',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'forest-1',
                'title' => '迷霧精靈林營地',
                'region_id' => 'region-forest',
                'calendar_id' => 'star',
                'location' => '迷霧精靈林',
                'weather' => '微風轉涼',
                'time_of_day' => '黃昏',
                'game_year' => 1100,
                'game_month' => 1,
                'game_day' => 1,
                'game_hour' => 18,
                'game_minute' => 30,
                'atmosphere' => '霧氣瀰漫，魔力微粒浮動',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'tower-1',
                'title' => '王都星詠魔法塔',
                'region_id' => 'region-capital',
                'calendar_id' => 'orion',
                'location' => '王都魔法塔',
                'weather' => '晴朗微風',
                'time_of_day' => '黃昏',
                'game_year' => 1100,
                'game_month' => 1,
                'game_day' => 1,
                'game_hour' => 18,
                'game_minute' => 30,
                'atmosphere' => '高聳石塔、星圖輝映',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::table('player_characters', function (Blueprint $table): void {
            $table->string('appearance_template', 64)->default('ordinary')->after('is_active');
            $table->json('starting_star_time')->nullable()->after('identity_card');
            $table->json('current_star_time')->nullable()->after('starting_star_time');
            $table->bigInteger('current_star_timestamp')->default(570241110)->after('current_star_time');
            $table->integer('birth_star_year')->default(1080)->after('current_star_timestamp');
            $table->bigInteger('birth_star_timestamp')->default(559873110)->after('birth_star_year');
            $table->unsignedInteger('age')->default(20)->after('birth_star_timestamp');
            $table->json('suspected_fields')->nullable()->after('age');
            $table->json('card_history')->nullable()->after('suspected_fields');
        });

        Schema::table('npc_character_knowledge', function (Blueprint $table): void {
            $table->json('learned_star_time')->nullable()->after('learned_at');
            $table->bigInteger('learned_star_timestamp')->default(0)->after('learned_star_time');
            $table->boolean('is_suspected')->default(false)->after('learned_star_timestamp');

            $table->index(['npc_id', 'target_character_id', 'learned_star_timestamp'], 'idx_npc_knowledge_star_time');
        });

        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->string('character_id', 26)->nullable()->after('sender_name');
            $table->bigInteger('star_timestamp')->default(0)->after('scene_snapshot');

            $table->index(['room_id', 'star_timestamp'], 'idx_chat_messages_room_star_time');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_chat_messages_room_star_time');
            $table->dropColumn(['character_id', 'star_timestamp']);
        });

        Schema::table('npc_character_knowledge', function (Blueprint $table): void {
            $table->dropIndex('idx_npc_knowledge_star_time');
            $table->dropColumn(['learned_star_time', 'learned_star_timestamp', 'is_suspected']);
        });

        Schema::table('player_characters', function (Blueprint $table): void {
            $table->dropColumn([
                'appearance_template',
                'starting_star_time',
                'current_star_time',
                'current_star_timestamp',
                'birth_star_year',
                'birth_star_timestamp',
                'age',
                'suspected_fields',
                'card_history',
            ]);
        });

        Schema::table('rooms', function (Blueprint $table): void {
            $table->dropColumn(['region_id', 'calendar_id', 'game_year', 'game_month', 'game_day', 'game_hour', 'game_minute']);
        });

        Schema::dropIfExists('regions');
        Schema::dropIfExists('calendars');
    }
};
