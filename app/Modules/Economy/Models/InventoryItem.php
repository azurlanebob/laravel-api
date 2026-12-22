<?php

declare(strict_types=1);

namespace App\Modules\Economy\Models;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use Illuminate\Database\Eloquent\Model;

final class InventoryItem extends Model
{
    public const string OWNER_CHARACTER = 'character';

    public const string OWNER_NPC = 'npc';

    public const string OWNER_LOCATION = 'location';

    public const string STATUS_INTACT = 'intact';

    public const string STATUS_EQUIPPED = 'equipped';

    public const string STATUS_DAMAGED = 'damaged';

    public const string STATUS_RUSTY = 'rusty';

    public const string STATUS_BROKEN = 'broken';

    public const string STATUS_DESTROYED = 'destroyed';

    protected $table = 'inventories';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'owner_type',
        'owner_id',
        'template_id',
        'custom_name',
        'original_name',
        'source_locale',
        'translations',
        'category',
        'quantity',
        'item_status',
        'instance_stats',
        'acquired_star_timestamp',
        'updated_star_timestamp',
        'is_trackable',
        'condition_score',
        'placement_state',
        'placement_note',
        'dropped_at_star_timestamp',
        'last_evaluated_star_timestamp',
        'terminated_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'quantity' => 'integer',
            'instance_stats' => 'array',
            'acquired_star_timestamp' => 'integer',
            'updated_star_timestamp' => 'integer',
            'is_trackable' => 'boolean',
            'condition_score' => 'integer',
            'dropped_at_star_timestamp' => 'integer',
            'last_evaluated_star_timestamp' => 'integer',
            'terminated_star_timestamp' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toContractArray(?ItemTemplate $template = null): array
    {
        $translations = is_array($this->translations) ? $this->translations : [];
        if ($template !== null && is_array($template->translations)) {
            $translations = array_merge($template->translations, $translations);
        }

        $canonicalName = trim((string) ($this->custom_name ?? ''));
        if ($canonicalName === '' && $template !== null) {
            $canonicalName = (string) $template->canonical_name;
        }
        $originalName = trim((string) ($this->original_name ?? ''));
        if ($originalName === '') {
            $originalName = $canonicalName;
        }

        $acquiredTs = (int) $this->acquired_star_timestamp;

        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'template_id' => $this->template_id !== null ? (string) $this->template_id : null,
            'template_code' => $template?->code,
            'canonical_name' => $canonicalName,
            'original_name' => $originalName,
            'source_locale' => (string) ($this->source_locale ?: 'en'),
            'translations' => $translations,
            'category' => (string) ($this->category ?: ($template?->category ?? 'narrative')),
            'rarity_tier' => $template ? (int) $template->rarity_tier : 1,
            'is_stackable' => $template ? (bool) $template->is_stackable : false,
            'quantity' => (int) $this->quantity,
            'item_status' => (string) $this->item_status,
            'instance_stats' => is_array($this->instance_stats) ? $this->instance_stats : [],
            'base_stats' => $template && is_array($template->base_stats) ? $template->base_stats : [],
            'base_value' => $template ? (int) $template->base_value : 0,
            'is_trackable' => (bool) $this->is_trackable,
            'condition_score' => (int) $this->condition_score,
            'acquired_star_timestamp' => $acquiredTs,
            'acquired_star_time' => $acquiredTs > 0 ? StarCalendar::fromTimestamp($acquiredTs) : null,
            'updated_star_timestamp' => (int) $this->updated_star_timestamp,
        ];
    }
}
