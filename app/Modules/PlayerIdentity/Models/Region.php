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
        'default_calendar_id',
        'climate_profile',
    ];

    protected function casts(): array
    {
        return [
            'climate_profile' => 'array',
        ];
    }

    /**
     * @return array{id: string, world_id: string, name: string, default_calendar_id: string, climate_profile: array<string, mixed>}
     */
    public function toContractArray(): array
    {
        return [
            'id' => (string) $this->id,
            'world_id' => (string) ($this->world_id ?: 'world_medieval'),
            'name' => (string) $this->name,
            'default_calendar_id' => (string) $this->default_calendar_id,
            'climate_profile' => is_array($this->climate_profile) ? $this->climate_profile : [],
        ];
    }
}
