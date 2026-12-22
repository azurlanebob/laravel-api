<?php

declare(strict_types=1);

namespace App\Modules\Economy\Models;

use Illuminate\Database\Eloquent\Model;

final class ItemTemplate extends Model
{
    protected $table = 'item_templates';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'code',
        'category',
        'canonical_name',
        'translations',
        'description',
        'rarity_tier',
        'is_stackable',
        'is_trackable',
        'base_value',
        'value_currency_id',
        'base_stats',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'rarity_tier' => 'integer',
            'is_stackable' => 'boolean',
            'is_trackable' => 'boolean',
            'base_value' => 'integer',
            'base_stats' => 'array',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toContractArray(): array
    {
        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'code' => (string) $this->code,
            'category' => (string) $this->category,
            'canonical_name' => (string) $this->canonical_name,
            'translations' => is_array($this->translations) ? $this->translations : [],
            'description' => $this->description !== null ? (string) $this->description : null,
            'rarity_tier' => (int) $this->rarity_tier,
            'is_stackable' => (bool) $this->is_stackable,
            'is_trackable' => (bool) $this->is_trackable,
            'base_value' => (int) $this->base_value,
            'value_currency_id' => $this->value_currency_id !== null ? (string) $this->value_currency_id : null,
            'base_stats' => is_array($this->base_stats) ? $this->base_stats : [],
        ];
    }
}
