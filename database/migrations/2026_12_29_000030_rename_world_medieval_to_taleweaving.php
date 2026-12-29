<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('worlds')) {
            return;
        }

        $world = DB::table('worlds')->where('id', 'world_medieval')->first();
        if ($world === null) {
            return;
        }

        $updates = [];

        $newName = 'Taleweaving（中世紀劍與魔法）';
        if ((string) ($world->name ?? '') !== $newName) {
            $updates['name'] = $newName;
        }

        $newDisplayName = 'Taleweaving';
        if ((string) ($world->display_name ?? '') !== $newDisplayName) {
            $updates['display_name'] = $newDisplayName;
        }

        $newSlug = 'taleweaving';
        if ((string) ($world->slug ?? '') !== $newSlug) {
            $updates['slug'] = $newSlug;
        }

        $newTonePrompt = 'for the medieval sword-and-magic RPG "Taleweaving". Preserve character tone, fantasy terminology, proper nouns, and punctuation naturally.';
        if (str_contains((string) ($world->localization_tone_prompt ?? ''), '"Storing"') || trim((string) ($world->localization_tone_prompt ?? '')) === '') {
            $updates['localization_tone_prompt'] = $newTonePrompt;
        }

        $genreRules = is_string($world->genre_rules)
            ? json_decode($world->genre_rules, true)
            : (is_array($world->genre_rules) ? $world->genre_rules : null);

        if (is_array($genreRules)) {
            $worldPrompt = (string) ($genreRules['world_prompt'] ?? '');
            if (str_contains($worldPrompt, 'Storing')) {
                $genreRules['world_prompt'] = str_replace('Storing', 'Taleweaving', $worldPrompt);
                $updates['genre_rules'] = json_encode($genreRules, JSON_UNESCAPED_UNICODE);
            }
        }

        if ($updates !== []) {
            $updates['updated_at'] = now('UTC');
            DB::table('worlds')->where('id', 'world_medieval')->update($updates);
        }

        try {
            Cache::forget('worldpack:world_medieval');
            if (config('cache.default') === 'redis') {
                Redis::connection('cache')->del('worldpack:world_medieval');
            }
        } catch (Throwable) {
            // Ignore cache invalidation errors during offline/test migrations.
        }
    }

    public function down(): void
    {
        // Non-destructive brand alignment migration
    }
};
