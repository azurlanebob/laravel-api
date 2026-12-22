<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class WorldPackSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/worlds/world_medieval.json');
        if (! is_file($path)) {
            return;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return;
        }
        $pack = json_decode($raw, true);
        if (! is_array($pack) || empty($pack['id'])) {
            return;
        }

        $now = now('UTC');
        DB::table('worlds')->updateOrInsert(
            ['id' => (string) $pack['id']],
            [
                'name' => (string) ($pack['name'] ?? $pack['id']),
                'display_name' => (string) ($pack['display_name'] ?? $pack['name'] ?? $pack['id']),
                'slug' => (string) ($pack['slug'] ?? $pack['id']),
                'genre' => (string) ($pack['genre'] ?? 'custom'),
                'description' => isset($pack['description']) ? (string) $pack['description'] : null,
                'is_active' => (bool) ($pack['is_active'] ?? true),
                'default_locale' => (string) ($pack['default_locale'] ?? 'en'),
                'localization_tone_prompt' => isset($pack['localization_tone_prompt']) ? (string) $pack['localization_tone_prompt'] : null,
                'default_actor_label' => (string) ($pack['default_actor_label'] ?? '無名旅人'),
                'default_actor_label_en' => (string) ($pack['default_actor_label_en'] ?? 'Nameless Traveler'),
                'default_origin_label' => (string) ($pack['default_origin_label'] ?? '旅人'),
                'default_origin_label_en' => (string) ($pack['default_origin_label_en'] ?? 'Traveler'),
                'default_room_id' => (string) ($pack['default_room_id'] ?? 'tavern-1'),
                'genre_rules' => json_encode($pack['genre_rules'] ?? [], JSON_UNESCAPED_UNICODE),
                'calendar_config' => json_encode($pack['calendar_config'] ?? [], JSON_UNESCAPED_UNICODE),
                'races' => json_encode($pack['races'] ?? [], JSON_UNESCAPED_UNICODE),
                'occupation_baselines' => json_encode($pack['occupation_baselines'] ?? [], JSON_UNESCAPED_UNICODE),
                'starting_character_policy' => json_encode($pack['starting_character_policy'] ?? [], JSON_UNESCAPED_UNICODE),
                'visual_pipeline' => json_encode($pack['visual_pipeline'] ?? [], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }
}
