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
            $table->string('source_locale', 16)->default('en')->after('character_id');
            $table->text('original_content')->nullable()->after('content');
        });

        Schema::create('chat_message_translations', function (Blueprint $table): void {
            $table->string('message_id', 32);
            $table->string('locale', 16);
            $table->text('translated_content');
            $table->timestamp('created_at', 3)->useCurrent();

            $table->primary(['message_id', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_message_translations');

        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropColumn(['source_locale', 'original_content']);
        });
    }
};
