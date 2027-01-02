<?php

declare(strict_types=1);

use App\Modules\World\Models\World;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('storybook_reading_states')) {
            Schema::create('storybook_reading_states', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
                $table->string('user_sub', 128);
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('entity_type', 16);
                $table->string('entity_id', 64);
                $table->boolean('is_favorited')->default(false);
                $table->bigInteger('favorited_updated_at_ms')->default(0);
                $table->string('last_read_message_id', 32)->nullable();
                $table->bigInteger('last_read_star_timestamp')->nullable();
                $table->string('last_read_chapter_id', 32)->nullable();
                $table->bigInteger('progress_updated_at_ms')->default(0);
                $table->timestamp('created_at', 3)->useCurrent();
                $table->timestamp('updated_at', 3)->nullable();

                $table->unique(
                    ['user_sub', 'world_id', 'entity_type', 'entity_id'],
                    'uq_sb_reading_state_user_entity',
                );
                $table->index(
                    ['user_sub', 'world_id', 'is_favorited', 'favorited_updated_at_ms'],
                    'idx_sb_reading_state_fav',
                );
            });
        }

        if (! Schema::hasTable('storybook_bookmarks')) {
            Schema::create('storybook_bookmarks', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
                $table->string('user_sub', 128);
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('entity_type', 16);
                $table->string('entity_id', 64);
                $table->string('message_id', 32);
                $table->string('chapter_id', 32)->nullable();
                $table->bigInteger('star_timestamp')->default(0);
                $table->string('note', 160)->nullable();
                $table->string('excerpt', 240)->nullable();
                $table->boolean('is_deleted')->default(false);
                $table->bigInteger('client_updated_at_ms')->default(0);
                $table->timestamp('created_at', 3)->useCurrent();
                $table->timestamp('updated_at', 3)->nullable();

                $table->unique(
                    ['user_sub', 'world_id', 'entity_type', 'entity_id', 'message_id'],
                    'uq_sb_bookmark_user_msg',
                );
                $table->index(
                    ['user_sub', 'world_id', 'entity_type', 'entity_id', 'star_timestamp', 'message_id'],
                    'idx_sb_bookmark_lookup',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('storybook_bookmarks');
        Schema::dropIfExists('storybook_reading_states');
    }
};
