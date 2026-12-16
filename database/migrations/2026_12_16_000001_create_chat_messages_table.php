<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_messages', function (Blueprint $table): void {
            // Lexicographically sortable ULID / Snowflake string ID for TiDB cursor pagination
            $table->string('id', 32)->primary();
            $table->string('room_id', 64);
            $table->string('sender_id', 64);
            $table->text('content');
            $table->string('attachment_url', 1024)->nullable();
            $table->timestamp('created_at', 3)->useCurrent();

            // Composite index tailored for TiDB range scan: WHERE room_id = ? AND id < ? ORDER BY id DESC LIMIT ?
            $table->index(['room_id', 'id'], 'idx_chat_messages_room_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
    }
};
