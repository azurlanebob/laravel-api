<?php

declare(strict_types=1);

use App\Modules\World\Models\World;
use Database\Seeders\LocationTimelineSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('worlds')) {
            $row = DB::table('worlds')->where('id', World::DEFAULT_WORLD_ID)->first();
            if ($row !== null && isset($row->genre_rules)) {
                $rules = is_string($row->genre_rules)
                    ? json_decode($row->genre_rules, true)
                    : (is_array($row->genre_rules) ? $row->genre_rules : null);

                if (is_array($rules)) {
                    if (! isset($rules['initial_residents']) && isset($rules['default_npcs']) && is_array($rules['default_npcs'])) {
                        $rules['initial_residents'] = $rules['default_npcs'];
                    }
                    unset($rules['default_npcs']);

                    $extraForbidden = [
                        '坦克', '虎式坦克', '戰車', '重火砲', '榴彈砲', '核武', '核彈', '核武器',
                        'tank', 'tiger tank', 'panzer', 'artillery', 'nuclear weapon', 'machine gun', 'assault rifle', 'handgun', 'rifle',
                    ];
                    $existing = is_array($rules['forbidden_concepts'] ?? null) ? $rules['forbidden_concepts'] : [];
                    $merged = array_values(array_unique(array_merge($existing, $extraForbidden)));
                    $rules['forbidden_concepts'] = $merged;

                    DB::table('worlds')
                        ->where('id', World::DEFAULT_WORLD_ID)
                        ->update([
                            'genre_rules' => json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'updated_at' => now('UTC'),
                        ]);
                }
            }
        }

        (new LocationTimelineSeeder)->seedInitialNpcTimeline();
    }

    public function down(): void
    {
        // Keep append-only NPC timeline entries and canonical genre_rules.
    }
};
