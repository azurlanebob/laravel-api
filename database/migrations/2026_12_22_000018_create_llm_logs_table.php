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
        if (Schema::hasTable('llm_logs')) {
            return;
        }

        Schema::create('llm_logs', function (Blueprint $table): void {
            $table->string('id', 26)->primary();
            $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
            $table->string('room_id', 64)->nullable();
            $table->string('role_type', 48);
            $table->string('entity_id', 64)->nullable();
            $table->string('provider', 64);
            $table->string('model', 128);
            $table->longText('prompt_text')->nullable();
            $table->longText('raw_response')->nullable();
            $table->string('parse_status', 32)->default('ok');
            $table->text('error_message')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('meta')->nullable();
            $table->timestamp('created_at', 3)->useCurrent();

            $table->index(['created_at'], 'idx_llm_logs_created_at');
            $table->index(['world_id', 'created_at'], 'idx_llm_logs_world_created_at');
            $table->index(['role_type', 'created_at'], 'idx_llm_logs_role_created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_logs');
    }
};
