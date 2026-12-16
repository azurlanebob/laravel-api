<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use Illuminate\Database\Eloquent\Model;

final class Calendar extends Model
{
    protected $table = 'calendars';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'name',
        'era_label',
        'year_offset',
        'is_canonical',
    ];

    protected function casts(): array
    {
        return [
            'year_offset' => 'integer',
            'is_canonical' => 'boolean',
        ];
    }

    /**
     * @return array{id: string, name: string, era_label: string, year_offset: int, is_canonical: bool}
     */
    public function toContractArray(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => (string) $this->name,
            'era_label' => (string) $this->era_label,
            'year_offset' => (int) $this->year_offset,
            'is_canonical' => (bool) $this->is_canonical,
        ];
    }
}
