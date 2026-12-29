<?php

declare(strict_types=1);

namespace App\Modules\World\Models;

use Illuminate\Database\Eloquent\Model;

final class World extends Model
{
    public const string DEFAULT_WORLD_ID = 'world_medieval';

    protected $table = 'worlds';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'name',
        'display_name',
        'slug',
        'genre',
        'description',
        'is_active',
        'default_locale',
        'localization_tone_prompt',
        'default_actor_label',
        'default_actor_label_en',
        'default_origin_label',
        'default_origin_label_en',
        'default_room_id',
        'genre_rules',
        'calendar_config',
        'races',
        'occupation_baselines',
        'starting_character_policy',
        'visual_pipeline',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'genre_rules' => 'array',
            'calendar_config' => 'array',
            'races' => 'array',
            'occupation_baselines' => 'array',
            'starting_character_policy' => 'array',
            'visual_pipeline' => 'array',
        ];
    }

    /**
     * Publicly safe projection for frontend character creation and UI rendering.
     * Deliberately omits internal genre_rules (world_prompt, forbidden_concepts, causality_intervention_style),
     * occupation_baselines, and visual_pipeline positive/negative prompt templates.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        $races = [];
        foreach (is_array($this->races) ? $this->races : [] as $race) {
            if (! is_array($race)) {
                continue;
            }
            $lifespan = max(1, (int) ($race['natural_lifespan_years'] ?? 100));
            $races[] = [
                'key' => (string) ($race['key'] ?? ''),
                'label' => (string) ($race['label'] ?? ''),
                'playable' => array_key_exists('playable', $race) ? (bool) $race['playable'] : true,
                'entity_kind' => (string) ($race['entity_kind'] ?? 'sentient'),
                'size_tier' => (string) ($race['size_tier'] ?? 'medium'),
                'natural_lifespan_years' => $lifespan,
                'adult_age' => \App\Modules\PlayerIdentity\Support\RaceAttributeCalculator::adultAge($lifespan),
                'translations' => is_array($race['translations'] ?? null) ? $race['translations'] : [],
                'public_description' => (string) ($race['public_description'] ?? ''),
            ];
        }

        $policy = is_array($this->starting_character_policy) ? $this->starting_character_policy : [];
        $visual = is_array($this->visual_pipeline) ? $this->visual_pipeline : [];
        $calendar = is_array($this->calendar_config) ? $this->calendar_config : [];
        $defaultScene = is_array($this->genre_rules['default_scene'] ?? null) ? $this->genre_rules['default_scene'] : [];
        $spatialConfig = is_array($this->genre_rules['spatial_config'] ?? null) ? $this->genre_rules['spatial_config'] : [];

        return [
            'id' => (string) $this->id,
            'name' => (string) $this->name,
            'display_name' => (string) ($this->display_name ?: $this->name),
            'slug' => (string) $this->slug,
            'genre' => (string) $this->genre,
            'description' => $this->description !== null ? (string) $this->description : null,
            'is_active' => (bool) $this->is_active,
            'default_locale' => (string) ($this->default_locale ?: 'en'),
            'default_actor_label' => (string) ($this->default_actor_label ?: '無名旅人'),
            'default_origin_label' => (string) ($this->default_origin_label ?: '旅人'),
            'default_room_id' => (string) ($this->default_room_id ?: 'tavern-1'),
            'default_scene_summary' => [
                'location' => (string) ($defaultScene['location'] ?? ''),
                'weather' => (string) ($defaultScene['weather'] ?? ''),
                'time_of_day' => (string) ($defaultScene['time_of_day'] ?? ''),
                'atmosphere' => (string) ($defaultScene['atmosphere'] ?? ''),
                'region_id' => (string) ($defaultScene['region_id'] ?? ''),
                'calendar_id' => (string) ($defaultScene['calendar_id'] ?? ''),
            ],
            'spatial_config' => $spatialConfig,
            'calendar_config' => $calendar,
            'races' => $races,
            'starting_character_policy' => $policy,
            'visual_style' => (string) ($visual['style_label'] ?? ''),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Complete internal WorldPack payload used by go-chat and internal admin APIs.
     *
     * @return array<string, mixed>
     */
    public function toInternalArray(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => (string) $this->name,
            'display_name' => (string) ($this->display_name ?: $this->name),
            'slug' => (string) $this->slug,
            'genre' => (string) $this->genre,
            'description' => $this->description !== null ? (string) $this->description : null,
            'is_active' => (bool) $this->is_active,
            'default_locale' => (string) ($this->default_locale ?: 'en'),
            'localization_tone_prompt' => $this->localization_tone_prompt !== null ? (string) $this->localization_tone_prompt : '',
            'default_actor_label' => (string) ($this->default_actor_label ?: '無名旅人'),
            'default_actor_label_en' => (string) ($this->default_actor_label_en ?: 'Nameless Traveler'),
            'default_origin_label' => (string) ($this->default_origin_label ?: '旅人'),
            'default_origin_label_en' => (string) ($this->default_origin_label_en ?: 'Traveler'),
            'default_room_id' => (string) ($this->default_room_id ?: 'tavern-1'),
            'genre_rules' => is_array($this->genre_rules) ? $this->genre_rules : [],
            'calendar_config' => is_array($this->calendar_config) ? $this->calendar_config : [],
            'races' => is_array($this->races) ? $this->races : [],
            'occupation_baselines' => is_array($this->occupation_baselines) ? $this->occupation_baselines : [],
            'starting_character_policy' => is_array($this->starting_character_policy) ? $this->starting_character_policy : [],
            'visual_pipeline' => is_array($this->visual_pipeline) ? $this->visual_pipeline : [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
