<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('worlds')) {
            return;
        }

        $row = DB::table('worlds')->where('id', 'world_medieval')->first();
        if ($row === null || ! isset($row->visual_pipeline)) {
            return;
        }

        $pipeline = is_string($row->visual_pipeline)
            ? json_decode($row->visual_pipeline, true)
            : (is_array($row->visual_pipeline) ? $row->visual_pipeline : null);

        if (! is_array($pipeline) || ! isset($pipeline['base_positive']) || ! is_string($pipeline['base_positive'])) {
            return;
        }

        $updated = str_replace(
            'authentic historical medieval fabric and leather textures',
            'authentic natural materials and textures',
            $pipeline['base_positive'],
        );

        if ($updated !== $pipeline['base_positive']) {
            $pipeline['base_positive'] = $updated;
            DB::table('worlds')
                ->where('id', 'world_medieval')
                ->update([
                    'visual_pipeline' => json_encode($pipeline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
        }
    }

    public function down(): void
    {
        // Non-destructive prompt tuning migration
    }
};
