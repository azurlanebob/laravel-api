<?php

declare(strict_types=1);

namespace App\Modules\World\Models;

use Illuminate\Database\Eloquent\Model;

final class Location extends Model
{
    public const string SECURITY_SAFE = 'safe';
    public const string SECURITY_NORMAL = 'normal';
    public const string SECURITY_DANGEROUS = 'dangerous';

    public const string TRAFFIC_HIGH = 'high';
    public const string TRAFFIC_MEDIUM = 'medium';
    public const string TRAFFIC_LOW = 'low';

    public const string ENV_INDOOR = 'indoor';
    public const string ENV_OUTDOOR_MILD = 'outdoor_mild';
    public const string ENV_HARSH = 'harsh';

    public const string KIND_INDOOR_FLOOR = 'indoor_floor';
    public const string KIND_LANDMARK = 'landmark';
    public const string KIND_MEDIUM_LANDMARK = 'medium_landmark';
    public const string KIND_OUTSKIRTS = 'outskirts';
    public const string KIND_SECTOR = 'sector';
    public const string KIND_ROAD = 'road';
    public const string KIND_NATURAL = 'natural';

    public const int CHUNK_SIZE_METERS = 1000;

    protected $table = 'locations';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'region_id',
        'canonical_name',
        'name',
        'subtitle',
        'subtitle_translations',
        'translations',
        'aliases',
        'description',
        'security_level',
        'traffic_level',
        'environment_type',
        'location_kind',
        'building_size',
        'construction_start_star_timestamp',
        'built_at_star_timestamp',
        'map_icon',
        'center_x',
        'center_y',
        'center_z',
        'min_x',
        'max_x',
        'min_y',
        'max_y',
        'min_z',
        'max_z',
        'chunk_x',
        'chunk_y',
        'default_status',
        'visual_seed',
        'visual_seed_prompt',
        'is_dynamic',
        'created_by_user_sub',
        'created_by_character_id',
        'created_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'subtitle_translations' => 'array',
            'translations' => 'array',
            'aliases' => 'array',
            'construction_start_star_timestamp' => 'integer',
            'built_at_star_timestamp' => 'integer',
            'center_x' => 'integer',
            'center_y' => 'integer',
            'center_z' => 'integer',
            'min_x' => 'integer',
            'max_x' => 'integer',
            'min_y' => 'integer',
            'max_y' => 'integer',
            'min_z' => 'integer',
            'max_z' => 'integer',
            'chunk_x' => 'integer',
            'chunk_y' => 'integer',
            'visual_seed' => 'integer',
            'is_dynamic' => 'boolean',
            'created_star_timestamp' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'region_id' => $this->region_id !== null ? (string) $this->region_id : null,
            'canonical_name' => (string) $this->canonical_name,
            'name' => (string) $this->name,
            'subtitle' => $this->subtitle !== null && trim((string) $this->subtitle) !== '' ? (string) $this->subtitle : null,
            'subtitle_translations' => is_array($this->subtitle_translations) ? $this->subtitle_translations : [],
            'translations' => is_array($this->translations) ? $this->translations : [],
            'aliases' => is_array($this->aliases) ? $this->aliases : [],
            'description' => $this->description !== null && trim((string) $this->description) !== '' ? (string) $this->description : null,
            'security_level' => (string) ($this->security_level ?: self::SECURITY_NORMAL),
            'traffic_level' => (string) ($this->traffic_level ?: self::TRAFFIC_MEDIUM),
            'environment_type' => (string) ($this->environment_type ?: self::ENV_OUTDOOR_MILD),
            'location_kind' => (string) ($this->location_kind ?: self::KIND_LANDMARK),
            'building_size' => $this->building_size !== null && trim((string) $this->building_size) !== '' ? (string) $this->building_size : null,
            'construction_start_star_timestamp' => (int) ($this->construction_start_star_timestamp ?? 0),
            'built_at_star_timestamp' => (int) ($this->built_at_star_timestamp ?? 0),
            'map_icon' => $this->map_icon !== null && trim((string) $this->map_icon) !== '' ? (string) $this->map_icon : null,
            'center_x' => (int) ($this->center_x ?? 0),
            'center_y' => (int) ($this->center_y ?? 0),
            'center_z' => (int) ($this->center_z ?? 0),
            'min_x' => (int) ($this->min_x ?? -500),
            'max_x' => (int) ($this->max_x ?? 500),
            'min_y' => (int) ($this->min_y ?? -500),
            'max_y' => (int) ($this->max_y ?? 500),
            'min_z' => (int) ($this->min_z ?? -10),
            'max_z' => (int) ($this->max_z ?? 30),
            'chunk_x' => (int) ($this->chunk_x ?? 0),
            'chunk_y' => (int) ($this->chunk_y ?? 0),
            'default_status' => (string) ($this->default_status ?: 'intact'),
            'is_dynamic' => (bool) $this->is_dynamic,
            'created_star_timestamp' => (int) ($this->created_star_timestamp ?? 0),
        ];
    }
}
