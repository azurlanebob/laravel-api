<?php

declare(strict_types=1);

namespace App\Modules\Economy\Models;

use Illuminate\Database\Eloquent\Model;

final class Wallet extends Model
{
    public const string OWNER_CHARACTER = 'character';

    public const string OWNER_NPC = 'npc';

    protected $table = 'wallets';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'owner_type',
        'owner_id',
        'currency_id',
        'balance',
        'updated_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'updated_star_timestamp' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toContractArray(?Currency $currency = null): array
    {
        $balance = (int) $this->balance;

        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'currency_id' => (string) $this->currency_id,
            'currency_code' => $currency ? (string) $currency->code : (string) $this->currency_id,
            'currency_name' => $currency ? (string) $currency->name : (string) $this->currency_id,
            'currency_translations' => $currency && is_array($currency->translations) ? $currency->translations : [],
            'denominations' => $currency && is_array($currency->denominations) ? $currency->denominations : [],
            'balance' => $balance,
            'breakdown' => $currency ? $currency->breakdownBalance($balance) : [],
            'updated_star_timestamp' => (int) $this->updated_star_timestamp,
        ];
    }
}
