<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use App\Modules\PlayerIdentity\Support\StarCalendar;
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
        'world_id',
        'starting_location',
        'pos_x',
        'pos_y',
        'pos_z',
        'last_heading',
        'travel_mode',
        'name',
        'is_active',
        'appearance_template',
        'appearance_seed_prompt',
        'visual_seed',
        'avatar_url',
        'visibility_profile',
        'identity_card',
        'starting_star_time',
        'current_star_time',
        'current_star_timestamp',
        'birth_star_year',
        'birth_star_timestamp',
        'age',
        'adult_height_cm',
        'adult_weight_kg',
        'natural_lifespan_years',
        'base_attributes',
        'appearance_profile',
        'suspected_fields',
        'card_history',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'pos_x' => 'integer',
            'pos_y' => 'integer',
            'pos_z' => 'integer',
            'visual_seed' => 'integer',
            'visibility_profile' => 'array',
            'identity_card' => 'array',
            'starting_star_time' => 'array',
            'current_star_time' => 'array',
            'current_star_timestamp' => 'integer',
            'birth_star_year' => 'integer',
            'birth_star_timestamp' => 'integer',
            'age' => 'integer',
            'adult_height_cm' => 'integer',
            'adult_weight_kg' => 'integer',
            'natural_lifespan_years' => 'integer',
            'base_attributes' => 'array',
            'appearance_profile' => 'array',
            'suspected_fields' => 'array',
            'card_history' => 'array',
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     user_sub: string,
     *     name: string,
     *     is_active: bool,
     *     appearance_template: string,
     *     age: int,
     *     birth_star_year: int,
     *     birth_star_timestamp: int,
     *     starting_star_time: array{year: int, month: int, day: int, hour: int, minute: int},
     *     current_star_time: array{year: int, month: int, day: int, hour: int, minute: int},
     *     current_star_timestamp: int,
     *     visibility_profile: array{
     *         race: string,
     *         gender: string,
     *         body_type: string,
     *         appearance_template: string,
     *         appearance_notes: string,
     *         visible_equipment: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>
     *     },
     *     identity_card: array{
     *         names: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>,
     *         origins: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>,
     *         titles: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>,
     *         skills: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>,
     *         passives: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>,
     *         items: list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>,
     *         backstory: string
     *     },
     *     suspected_fields: array<string, mixed>,
     *     card_history: list<array<string, mixed>>,
     *     created_at: ?string,
     *     updated_at: ?string
     * }
     */
    public function toContractArray(): array
    {
        $vis = is_array($this->visibility_profile) ? $this->visibility_profile : [];
        $card = is_array($this->identity_card) ? $this->identity_card : [];
        $defaultStart = StarCalendar::defaultStartTime();
        $startTime = is_array($this->starting_star_time)
            ? StarCalendar::normalize($this->starting_star_time)
            : $defaultStart;
        $currentTime = is_array($this->current_star_time)
            ? StarCalendar::normalize($this->current_star_time)
            : $startTime;
        $currentTs = $this->current_star_timestamp ? (int) $this->current_star_timestamp : StarCalendar::toTimestamp($currentTime);
        $age = $this->age ? (int) $this->age : 20;
        $birthYear = $this->birth_star_year !== null ? (int) $this->birth_star_year : ($startTime['year'] - $age);
        $birthTs = $this->birth_star_timestamp ? (int) $this->birth_star_timestamp : StarCalendar::deriveBirth($startTime, $age)['birth_star_timestamp'];
        $template = (string) ($this->appearance_template ?: ($vis['appearance_template'] ?? 'ordinary'));

        $appearanceNotes = trim((string) ($vis['appearance_notes'] ?? ''));
        if ($appearanceNotes === '') {
            $appearanceNotes = '一般長相';
        }
        $appearanceNotesEN = trim((string) ($vis['appearance_notes_en'] ?? ''));
        $appearanceTranslations = is_array($vis['appearance_translations'] ?? null)
            ? $vis['appearance_translations']
            : [];

        $visPayload = [
            'race' => (string) ($vis['race'] ?? '人類'),
            'gender' => (string) ($vis['gender'] ?? '未指定'),
            'body_type' => (string) ($vis['body_type'] ?? '一般體型'),
            'appearance_template' => $template,
            'appearance_notes' => $appearanceNotes,
            'visible_equipment' => self::normalizeEntryList($vis['visible_equipment'] ?? []),
        ];
        if ($appearanceNotesEN !== '') {
            $visPayload['appearance_notes_en'] = $appearanceNotesEN;
        }
        if ($appearanceTranslations !== []) {
            $visPayload['appearance_translations'] = $appearanceTranslations;
        }

        return [
            'id' => (string) $this->id,
            'user_sub' => (string) $this->user_sub,
            'world_id' => (string) ($this->world_id ?: 'world_medieval'),
            'starting_location' => is_string($this->starting_location) && trim($this->starting_location) !== ''
                ? trim($this->starting_location)
                : null,
            'pos_x' => (int) ($this->pos_x ?? 0),
            'pos_y' => (int) ($this->pos_y ?? 0),
            'pos_z' => (int) ($this->pos_z ?? 0),
            'last_heading' => is_string($this->last_heading) && trim($this->last_heading) !== ''
                ? trim($this->last_heading)
                : 'north',
            'travel_mode' => is_string($this->travel_mode) && trim($this->travel_mode) !== ''
                ? trim($this->travel_mode)
                : 'walk',
            'name' => (string) $this->name,
            'is_active' => (bool) $this->is_active,
            'appearance_template' => $template,
            'avatar_url' => trim((string) ($this->avatar_url ?? '')) !== '' ? trim((string) $this->avatar_url) : null,
            'avatars' => [],
            'age' => $age,
            'birth_star_year' => $birthYear,
            'birth_star_timestamp' => $birthTs,
            'starting_star_time' => $startTime,
            'current_star_time' => $currentTime,
            'current_star_timestamp' => $currentTs,
            'visibility_profile' => $visPayload,
            'identity_card' => [
                'names' => self::normalizeEntryList($card['names'] ?? []),
                'origins' => self::normalizeEntryList($card['origins'] ?? []),
                'titles' => self::normalizeEntryList($card['titles'] ?? []),
                'skills' => self::normalizeEntryList($card['skills'] ?? []),
                'passives' => self::normalizeEntryList($card['passives'] ?? []),
                'items' => self::normalizeEntryList($card['items'] ?? []),
                'backstory' => (string) ($card['backstory'] ?? ''),
            ],
            'suspected_fields' => is_array($this->suspected_fields) ? $this->suspected_fields : [],
            'card_history' => is_array($this->card_history) ? array_values($this->card_history) : [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Normalize either legacy BOB-5 string tags or BOB-6/BOB-9 timestamped entries into canonical CardEntry format.
     *
     * @param  mixed  $raw
     * @return list<array{value: string, status: string, recorded_at: ?string, recorded_star_time: ?array<string, int>, note: ?string}>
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
                    'recorded_star_time' => null,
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
                $recordedStarTime = isset($item['recorded_star_time']) && is_array($item['recorded_star_time'])
                    ? StarCalendar::normalize($item['recorded_star_time'])
                    : null;
                $note = isset($item['note']) && trim((string) $item['note']) !== ''
                    ? trim((string) $item['note'])
                    : null;

                $out[] = [
                    'value' => $val,
                    'status' => $status,
                    'recorded_at' => $recordedAt,
                    'recorded_star_time' => $recordedStarTime,
                    'note' => $note,
                ];
            }
        }

        return $out;
    }
}
