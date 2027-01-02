<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use Illuminate\Database\Eloquent\Model;

final class Region extends Model
{
    protected $table = 'regions';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'name',
        'translations',
        'default_calendar_id',
        'climate_profile',
        'macro_terrain',
        'min_x',
        'max_x',
        'min_y',
        'max_y',
        'created_by_user_sub',
        'created_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'climate_profile' => 'array',
            'min_x' => 'integer',
            'max_x' => 'integer',
            'min_y' => 'integer',
            'max_y' => 'integer',
            'created_star_timestamp' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toContractArray(): array
    {
        $out = [
            'id' => (string) $this->id,
            'world_id' => (string) ($this->world_id ?: 'world_medieval'),
            'name' => (string) $this->name,
            'translations' => is_array($this->translations) ? $this->translations : [],
            'default_calendar_id' => (string) $this->default_calendar_id,
            'climate_profile' => is_array($this->climate_profile) ? $this->climate_profile : [],
        ];
        if ($this->macro_terrain !== null && trim((string) $this->macro_terrain) !== '') {
            $out['macro_terrain'] = (string) $this->macro_terrain;
        }
        if ($this->min_x !== null && $this->max_x !== null && $this->min_y !== null && $this->max_y !== null) {
            $out['min_x'] = (int) $this->min_x;
            $out['max_x'] = (int) $this->max_x;
            $out['min_y'] = (int) $this->min_y;
            $out['max_y'] = (int) $this->max_y;
        }
        $out['created_star_timestamp'] = (int) ($this->created_star_timestamp ?? 0);

        return $out;
    }
}
