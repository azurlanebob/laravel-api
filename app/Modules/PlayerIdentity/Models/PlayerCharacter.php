<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use Illuminate\Database\Eloquent\Model;

final class PlayerCharacter extends Model
{
    public const string STATUS_CONFIRMED = 'confirmed';

    public const string STATUS_SUSPECTED = 'suspected';

    public const string STATUS_HISTORICAL = 'historical';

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
     *         visible_equipment: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>
     *     },
     *     identity_card: array{
     *         names: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>,
     *         origins: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>,
     *         titles: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>,
     *         skills: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>,
     *         passives: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>,
     *         items: list<array{value: string, status: string, recorded_at: ?string, note: ?string}>,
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

        $appearanceNotes = trim((string) ($vis['appearance_notes'] ?? ''));
        if ($appearanceNotes === '') {
            $appearanceNotes = '一般長相';
        }

        return [
            'id' => (string) $this->id,
            'user_sub' => (string) $this->user_sub,
            'name' => (string) $this->name,
            'is_active' => (bool) $this->is_active,
            'visibility_profile' => [
                'race' => (string) ($vis['race'] ?? '人類'),
                'body_type' => (string) ($vis['body_type'] ?? ''),
                'appearance_notes' => $appearanceNotes,
                'visible_equipment' => self::normalizeEntryList($vis['visible_equipment'] ?? []),
            ],
            'identity_card' => [
                'names' => self::normalizeEntryList($card['names'] ?? []),
                'origins' => self::normalizeEntryList($card['origins'] ?? []),
                'titles' => self::normalizeEntryList($card['titles'] ?? []),
                'skills' => self::normalizeEntryList($card['skills'] ?? []),
                'passives' => self::normalizeEntryList($card['passives'] ?? []),
                'items' => self::normalizeEntryList($card['items'] ?? []),
                'backstory' => (string) ($card['backstory'] ?? ''),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Normalize either legacy BOB-5 string tags or BOB-6 timestamped entries into canonical CardEntry format.
     *
     * @param  mixed  $raw
     * @return list<array{value: string, status: string, recorded_at: ?string, note: ?string}>
     */
    public static function normalizeEntryList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $val = trim($item);
                if ($val === '') {
                    continue;
                }
                $out[] = [
                    'value' => $val,
                    'status' => self::STATUS_CONFIRMED,
                    'recorded_at' => null,
                    'note' => null,
                ];
                continue;
            }

            if (is_array($item)) {
                $val = trim((string) ($item['value'] ?? ''));
                if ($val === '') {
                    continue;
                }
                $status = (string) ($item['status'] ?? self::STATUS_CONFIRMED);
                if (! in_array($status, [self::STATUS_CONFIRMED, self::STATUS_SUSPECTED, self::STATUS_HISTORICAL], true)) {
                    $status = self::STATUS_CONFIRMED;
                }
                $recordedAt = isset($item['recorded_at']) && trim((string) $item['recorded_at']) !== ''
                    ? trim((string) $item['recorded_at'])
                    : null;
                $note = isset($item['note']) && trim((string) $item['note']) !== ''
                    ? trim((string) $item['note'])
                    : null;

                $out[] = [
                    'value' => $val,
                    'status' => $status,
                    'recorded_at' => $recordedAt,
                    'note' => $note,
                ];
            }
        }

        return $out;
    }
}
