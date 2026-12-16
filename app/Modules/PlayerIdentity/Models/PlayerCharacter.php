<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use App\Modules\PlayerIdentity\Support\StarCalendar;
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
        'appearance_template',
        'visibility_profile',
        'identity_card',
        'starting_star_time',
        'current_star_time',
        'current_star_timestamp',
        'birth_star_year',
        'birth_star_timestamp',
        'age',
        'suspected_fields',
        'card_history',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'visibility_profile' => 'array',
            'identity_card' => 'array',
            'starting_star_time' => 'array',
            'current_star_time' => 'array',
            'current_star_timestamp' => 'integer',
            'birth_star_year' => 'integer',
            'birth_star_timestamp' => 'integer',
            'age' => 'integer',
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

        return [
            'id' => (string) $this->id,
            'user_sub' => (string) $this->user_sub,
            'name' => (string) $this->name,
            'is_active' => (bool) $this->is_active,
            'appearance_template' => $template,
            'age' => $age,
            'birth_star_year' => $birthYear,
            'birth_star_timestamp' => $birthTs,
            'starting_star_time' => $startTime,
            'current_star_time' => $currentTime,
            'current_star_timestamp' => $currentTs,
            'visibility_profile' => [
                'race' => (string) ($vis['race'] ?? '人類'),
                'gender' => (string) ($vis['gender'] ?? '未指定'),
                'body_type' => (string) ($vis['body_type'] ?? '一般體型'),
                'appearance_template' => $template,
                'appearance_notes' => (string) ($vis['appearance_notes'] ?? '一般長相'),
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
            'suspected_fields' => is_array($this->suspected_fields) ? $this->suspected_fields : [],
            'card_history' => is_array($this->card_history) ? array_values($this->card_history) : [],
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
