<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use Illuminate\Database\Eloquent\Model;

final class PlayerCharacter extends Model
{
    protected $table = 'player_characters';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_sub',
        'name',
        'is_active',
        'visibility_profile',
        'identity_card',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'visibility_profile' => 'array',
            'identity_card' => 'array',
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     user_sub: string,
     *     name: string,
     *     is_active: bool,
     *     visibility_profile: array{
     *         race: string,
     *         body_type: string,
     *         appearance_notes: string,
     *         visible_equipment: list<string>
     *     },
     *     identity_card: array{
     *         origins: list<string>,
     *         titles: list<string>,
     *         skills: list<string>,
     *         passives: list<string>,
     *         items: list<string>,
     *         backstory: string
     *     },
     *     created_at: ?string,
     *     updated_at: ?string
     * }
     */
    public function toContractArray(): array
    {
        $vis = is_array($this->visibility_profile) ? $this->visibility_profile : [];
        $card = is_array($this->identity_card) ? $this->identity_card : [];

        return [
            'id' => (string) $this->id,
            'user_sub' => (string) $this->user_sub,
            'name' => (string) $this->name,
            'is_active' => (bool) $this->is_active,
            'visibility_profile' => [
                'race' => (string) ($vis['race'] ?? '人類'),
                'body_type' => (string) ($vis['body_type'] ?? ''),
                'appearance_notes' => (string) ($vis['appearance_notes'] ?? ''),
                'visible_equipment' => self::stringList($vis['visible_equipment'] ?? []),
            ],
            'identity_card' => [
                'origins' => self::stringList($card['origins'] ?? []),
                'titles' => self::stringList($card['titles'] ?? []),
                'skills' => self::stringList($card['skills'] ?? []),
                'passives' => self::stringList($card['passives'] ?? []),
                'items' => self::stringList($card['items'] ?? []),
                'backstory' => (string) ($card['backstory'] ?? ''),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private static function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), $raw),
            static fn (string $v): bool => $v !== '',
        ));
    }
}
