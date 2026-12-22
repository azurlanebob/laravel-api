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

    protected $table = 'locations';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'region_id',
        'canonical_name',
        'name',
        'translations',
        'aliases',
        'security_level',
        'traffic_level',
        'environment_type',
        'default_status',
        'visual_seed',
        'visual_seed_prompt',
        'is_dynamic',
        'created_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'aliases' => 'array',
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
            'translations' => is_array($this->translations) ? $this->translations : [],
            'aliases' => is_array($this->aliases) ? $this->aliases : [],
            'security_level' => (string) ($this->security_level ?: self::SECURITY_NORMAL),
            'traffic_level' => (string) ($this->traffic_level ?: self::TRAFFIC_MEDIUM),
            'environment_type' => (string) ($this->environment_type ?: self::ENV_OUTDOOR_MILD),
            'default_status' => (string) ($this->default_status ?: 'intact'),
            'is_dynamic' => (bool) $this->is_dynamic,
        ];
    }
}
