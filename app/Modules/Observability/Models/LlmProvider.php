<?php

declare(strict_types=1);

namespace App\Modules\Observability\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Dynamic LLM provider routing configuration stored in TiDB.
 * Stores only Infisical environment variable key names (never plaintext API keys).
 */
class LlmProvider extends Model
{
    protected $table = 'llm_providers';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'provider_key',
        'display_name',
        'tier',
        'driver',
        'base_url',
        'base_url_env',
        'api_key_env',
        'model',
        'sort_order',
        'is_enabled',
        'timeout_sec',
        'cooldown_sec',
        'options',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_enabled' => 'boolean',
            'timeout_sec' => 'integer',
            'cooldown_sec' => 'integer',
            'options' => 'array',
        ];
    }
}
