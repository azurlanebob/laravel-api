<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('player_characters', function (Blueprint $table): void {
            $table->string('id', 26)->primary();
            $table->string('user_sub', 128);
            $table->string('name', 64);
            $table->boolean('is_active')->default(false);
            $table->json('visibility_profile');
            $table->json('identity_card');
            $table->timestamps();

            $table->index(['user_sub', 'is_active'], 'idx_player_characters_user_active');
            $table->index('user_sub', 'idx_player_characters_user_sub');
        });

        Schema::create('npc_character_knowledge', function (Blueprint $table): void {
            $table->string('id', 26)->primary();
            $table->string('npc_id', 64);
            $table->string('target_character_id', 26);
            $table->string('fact_category', 32);
            $table->string('fact_content', 255);
            $table->string('source_type', 32);
            $table->string('source_actor_id', 128)->nullable();
            $table->string('source_actor_name', 120);
            $table->string('room_id', 64)->nullable();
            $table->timestamp('learned_at', 3)->useCurrent();
            $table->timestamps();

            // Deliberately no unique constraint on fact_content so the same fact
            // can carry multiple dated records from different sources.
            $table->index(['npc_id', 'target_character_id', 'learned_at'], 'idx_npc_knowledge_npc_target_time');
            $table->index(['target_character_id', 'learned_at'], 'idx_npc_knowledge_target_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('npc_character_knowledge');
        Schema::dropIfExists('player_characters');
    }
};
