<?php

declare(strict_types=1);

namespace App\Modules\Economy\Models;

use Illuminate\Database\Eloquent\Model;

final class Currency extends Model
{
    protected $table = 'currencies';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'code',
        'name',
        'base_unit_name',
        'denominations',
        'exchange_rate_to_base',
        'is_default',
        'is_active',
        'translations',
    ];

    protected function casts(): array
    {
        return [
            'denominations' => 'array',
            'exchange_rate_to_base' => 'float',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'translations' => 'array',
        ];
    }

    /**
     * Decompose a base-unit integer balance into multi-tier denominations (largest to smallest).
     *
     * @return list<array{key: string, label: string, multiplier: int, amount: int, translations: array<string, string>}>
     */
    public function breakdownBalance(int $balance): array
    {
        $denoms = is_array($this->denominations) ? $this->denominations : [];
        usort($denoms, static function (mixed $a, mixed $b): int {
            $ma = is_array($a) ? (int) ($a['multiplier'] ?? 1) : 1;
            $mb = is_array($b) ? (int) ($b['multiplier'] ?? 1) : 1;

            return $mb <=> $ma;
        });

        $remaining = max(0, $balance);
        $out = [];
        foreach ($denoms as $d) {
            if (! is_array($d)) {
                continue;
            }
            $mult = max(1, (int) ($d['multiplier'] ?? 1));
            $amt = intdiv($remaining, $mult);
            $remaining %= $mult;
            $out[] = [
                'key' => (string) ($d['key'] ?? ''),
                'label' => (string) ($d['label'] ?? $d['key'] ?? ''),
                'multiplier' => $mult,
                'amount' => $amt,
                'translations' => is_array($d['translations'] ?? null) ? $d['translations'] : [],
            ];
        }

        return $out;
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
            'name' => (string) $this->name,
            'base_unit_name' => (string) $this->base_unit_name,
            'denominations' => is_array($this->denominations) ? $this->denominations : [],
            'exchange_rate_to_base' => (float) $this->exchange_rate_to_base,
            'is_default' => (bool) $this->is_default,
            'is_active' => (bool) $this->is_active,
            'translations' => is_array($this->translations) ? $this->translations : [],
        ];
    }
}
