<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->string('sender_type', 16)->default('user')->after('room_id');
            $table->string('sender_name', 120)->nullable()->after('sender_id');
            $table->json('scene_snapshot')->nullable()->after('attachment_url');
        });

        Schema::create('npcs', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('name', 120);
            $table->string('race', 64)->default('人類');
            $table->string('rpg_class', 64)->default('冒險者');
            $table->text('persona_prompt');
            $table->string('speaking_style', 255)->nullable();
            $table->string('avatar_url', 1024)->nullable();
            $table->timestamps();
        });

        Schema::create('rooms', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('title', 160);
            $table->string('location', 120)->default('港邊酒館');
            $table->string('weather', 64)->default('晴朗微風');
            $table->string('time_of_day', 32)->default('黃昏');
            $table->string('atmosphere', 255)->default('溫暖熱鬧');
            $table->text('scene_context')->nullable();
            $table->timestamps();
        });

        Schema::create('room_npcs', function (Blueprint $table): void {
            $table->string('room_id', 64);
            $table->string('npc_id', 64);
            $table->boolean('is_active')->default(true);
            $table->string('mood', 64)->default('平靜');
            $table->timestamps();

            $table->primary(['room_id', 'npc_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_npcs');
        Schema::dropIfExists('rooms');
        Schema::dropIfExists('npcs');

        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropColumn(['sender_type', 'sender_name', 'scene_snapshot']);
        });
    }
};
