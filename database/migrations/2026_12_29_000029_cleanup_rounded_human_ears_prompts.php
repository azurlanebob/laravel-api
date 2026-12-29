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
        $now = now('UTC');

        $stripEarClauses = static function (string $raw): string {
            $parts = [];
            foreach (explode(',', $raw) as $seg) {
                $clean = trim($seg);
                if ($clean === '') {
                    continue;
                }
                $lower = strtolower($clean);
                if (in_array($lower, ['rounded human ears', 'round human ears', 'human ears'], true)) {
                    continue;
                }
                $parts[] = $clean;
            }

            return implode(', ', $parts);
        };

        if (Schema::hasTable('worlds')) {
            foreach (DB::table('worlds')->get(['id', 'races']) as $worldRow) {
                $worldId = (string) $worldRow->id;
                $races = is_string($worldRow->races)
                    ? json_decode($worldRow->races, true)
                    : (is_array($worldRow->races) ? $worldRow->races : null);

                if (! is_array($races)) {
                    continue;
                }

                $changed = false;
                foreach ($races as $idx => $race) {
                    if (! is_array($race)) {
                        continue;
                    }
                    $traits = (string) ($race['mandatory_visual_traits_en'] ?? '');
                    if ($traits === '') {
                        continue;
                    }
                    $cleaned = $stripEarClauses($traits);
                    if ($cleaned === '' && strtolower(trim((string) ($race['key'] ?? ''))) === 'human') {
                        $cleaned = 'human proportions';
                    }
                    if ($cleaned !== $traits) {
                        $races[$idx]['mandatory_visual_traits_en'] = $cleaned;
                        $changed = true;
                    }
                }

                if ($changed) {
                    DB::table('worlds')
                        ->where('id', $worldId)
                        ->update([
                            'races' => json_encode($races, JSON_UNESCAPED_UNICODE),
                            'updated_at' => $now,
                        ]);
                }

                try {
                    Cache::forget("worldpack:{$worldId}");
                    if (config('cache.default') === 'redis') {
                        Redis::connection('cache')->del("worldpack:{$worldId}");
                    }
                } catch (Throwable) {
                    // Ignore cache invalidation errors during offline/test migrations.
                }
            }
        }

        foreach (['npcs', 'player_characters'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'appearance_seed_prompt')) {
                continue;
            }

            $rows = DB::table($table)
                ->whereNotNull('appearance_seed_prompt')
                ->where('appearance_seed_prompt', '!=', '')
                ->get(['id', 'appearance_seed_prompt']);

            foreach ($rows as $row) {
                $original = (string) $row->appearance_seed_prompt;
                $cleaned = $stripEarClauses($original);
                if ($cleaned !== $original) {
                    DB::table($table)
                        ->where('id', $row->id)
                        ->update([
                            'appearance_seed_prompt' => $cleaned,
                            'updated_at' => $now,
                        ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Non-destructive prompt cleanup migration
    }
};
