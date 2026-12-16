<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Services;

use App\Modules\PlayerIdentity\Models\NpcCharacterKnowledge;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Support\Tracing\OtlpTracer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PlayerCharacterService
{
    public const string DEFAULT_NAME = '無名旅人';

    /**
     * Whitelisted first-glance appearance templates for character creation.
     *
     * @var array<string, array{race: string, body_type: string, appearance_notes: string}>
     */
    private const array APPEARANCE_TEMPLATES = [
        'ordinary' => [
            'race' => '人類',
            'body_type' => '',
            'appearance_notes' => '一般長相',
        ],
        'traveler' => [
            'race' => '人類',
            'body_type' => '勻稱',
            'appearance_notes' => '風塵僕僕的旅裝，神色平靜',
        ],
        'rugged' => [
            'race' => '人類',
            'body_type' => '高大結實',
            'appearance_notes' => '神色沉穩、略帶風霜的冒險者氣息',
        ],
        'elegant' => [
            'race' => '人類',
            'body_type' => '修長',
            'appearance_notes' => '衣著整潔得體，舉止從容',
        ],
    ];

    public function __construct(
        private readonly OtlpTracer $tracer,
    ) {}

    /**
     * List all characters belonging to a user, provisioning a minimalist "無名旅人" starter if none exist.
     *
     * @return array{data: list<array<string, mixed>>, active_character_id: string}
     */
    public function listCharacters(string $userSub): array
    {
        return $this->tracer->traceChild(
            'tidb.player_characters.list',
            ['db.system' => 'mysql', 'db.operation' => 'SELECT', 'db.sql.table' => 'player_characters'],
            function () use ($userSub): array {
                $characters = PlayerCharacter::query()
                    ->where('user_sub', $userSub)
                    ->orderByDesc('is_active')
                    ->orderBy('created_at')
                    ->get();

                if ($characters->isEmpty()) {
                    $starter = $this->createMinimalistStarter($userSub);
                    return [
                        'data' => [$starter->toContractArray()],
                        'active_character_id' => (string) $starter->id,
                    ];
                }

                $active = $characters->firstWhere('is_active', true);
                if ($active === null) {
                    $active = $characters->first();
                    if ($active !== null) {
                        $active->is_active = true;
                        $active->save();
                    }
                }

                return [
                    'data' => $characters->map(static fn (PlayerCharacter $c): array => $c->toContractArray())->values()->all(),
                    'active_character_id' => $active !== null ? (string) $active->id : '',
                ];
            },
        );
    }

    /**
     * Create a new nameless minimalist character for the user and optionally activate it.
     * Player-supplied names, skills, titles, or custom identity fields are ignored per canonical rules.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createCharacter(string $userSub, array $input): array
    {
        return $this->tracer->traceChild(
            'tidb.player_characters.create',
            ['db.system' => 'mysql', 'db.operation' => 'INSERT', 'db.sql.table' => 'player_characters'],
            function () use ($userSub, $input): array {
                $shouldActivate = array_key_exists('activate', $input) ? (bool) $input['activate'] : true;
                $hasAny = PlayerCharacter::query()->where('user_sub', $userSub)->exists();
                if (! $hasAny) {
                    $shouldActivate = true;
                }

                $templateKey = isset($input['appearance_template']) ? (string) $input['appearance_template'] : 'ordinary';
                $visibility = $this->visibilityFromTemplate($templateKey);
                $identityCard = $this->defaultIdentityCard();

                $character = DB::transaction(function () use ($userSub, $shouldActivate, $visibility, $identityCard): PlayerCharacter {
                    if ($shouldActivate) {
                        PlayerCharacter::query()
                            ->where('user_sub', $userSub)
                            ->update(['is_active' => false]);
                    }

                    return PlayerCharacter::query()->create([
                        'id' => strtoupper((string) Str::ulid()),
                        'user_sub' => $userSub,
                        'name' => self::DEFAULT_NAME,
                        'is_active' => $shouldActivate,
                        'visibility_profile' => $visibility,
                        'identity_card' => $identityCard,
                    ]);
                });

                return $character->toContractArray();
            },
        );
    }

    /**
     * Switch the user's active character.
     *
     * @return array<string, mixed>
     */
    public function activateCharacter(string $userSub, string $characterId): array
    {
        return $this->tracer->traceChild(
            'tidb.player_characters.activate',
            ['db.system' => 'mysql', 'db.operation' => 'UPDATE', 'db.sql.table' => 'player_characters'],
            function () use ($userSub, $characterId): array {
                $character = $this->findOwnedCharacterOrFail($userSub, $characterId);

                DB::transaction(function () use ($userSub, $character): void {
                    PlayerCharacter::query()
                        ->where('user_sub', $userSub)
                        ->update(['is_active' => false]);

                    $character->is_active = true;
                    $character->save();
                });

                return $character->refresh()->toContractArray();
            },
        );
    }

    /**
     * List all NPC knowledge facts recorded for a specific character (optionally filtered by npc_id).
     *
     * @return list<array<string, mixed>>
     */
    public function listNpcKnowledge(string $userSub, string $characterId, ?string $npcId = null): array
    {
        $this->findOwnedCharacterOrFail($userSub, $characterId);

        return $this->tracer->traceChild(
            'tidb.npc_character_knowledge.list',
            ['db.system' => 'mysql', 'db.operation' => 'SELECT', 'db.sql.table' => 'npc_character_knowledge'],
            function () use ($characterId, $npcId): array {
                $query = NpcCharacterKnowledge::query()
                    ->where('target_character_id', $characterId)
                    ->orderByDesc('learned_at')
                    ->orderByDesc('id');

                if ($npcId !== null && $npcId !== '') {
                    $query->where('npc_id', $npcId);
                }

                return $query
                    ->get()
                    ->map(static fn (NpcCharacterKnowledge $item): array => $item->toContractArray())
                    ->values()
                    ->all();
            },
        );
    }

    /**
     * Append a dated, sourced knowledge record for an NPC about a character.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function recordNpcKnowledge(string $userSub, string $characterId, array $input): array
    {
        $this->findOwnedCharacterOrFail($userSub, $characterId);

        return $this->tracer->traceChild(
            'tidb.npc_character_knowledge.create',
            ['db.system' => 'mysql', 'db.operation' => 'INSERT', 'db.sql.table' => 'npc_character_knowledge'],
            function () use ($characterId, $input): array {
                $learnedAt = isset($input['learned_at']) && trim((string) $input['learned_at']) !== ''
                    ? Carbon::parse((string) $input['learned_at'])->utc()
                    : Carbon::now('UTC');

                $record = NpcCharacterKnowledge::query()->create([
                    'id' => strtoupper((string) Str::ulid()),
                    'npc_id' => trim((string) $input['npc_id']),
                    'target_character_id' => $characterId,
                    'fact_category' => trim((string) $input['fact_category']),
                    'fact_content' => mb_substr(trim((string) $input['fact_content']), 0, 255),
                    'source_type' => trim((string) $input['source_type']),
                    'source_actor_id' => isset($input['source_actor_id']) && trim((string) $input['source_actor_id']) !== ''
                        ? trim((string) $input['source_actor_id'])
                        : null,
                    'source_actor_name' => mb_substr(trim((string) $input['source_actor_name']), 0, 120),
                    'room_id' => isset($input['room_id']) && trim((string) $input['room_id']) !== ''
                        ? trim((string) $input['room_id'])
                        : null,
                    'learned_at' => $learnedAt,
                ]);

                return $record->toContractArray();
            },
        );
    }

    public function deleteNpcKnowledge(string $userSub, string $characterId, string $knowledgeId): void
    {
        $this->findOwnedCharacterOrFail($userSub, $characterId);

        $deleted = NpcCharacterKnowledge::query()
            ->where('id', $knowledgeId)
            ->where('target_character_id', $characterId)
            ->delete();

        if ($deleted === 0) {
            throw (new ModelNotFoundException)->setModel(NpcCharacterKnowledge::class, [$knowledgeId]);
        }
    }

    private function findOwnedCharacterOrFail(string $userSub, string $characterId): PlayerCharacter
    {
        $character = PlayerCharacter::query()
            ->where('id', $characterId)
            ->where('user_sub', $userSub)
            ->first();

        if ($character === null) {
            throw (new ModelNotFoundException)->setModel(PlayerCharacter::class, [$characterId]);
        }

        return $character;
    }

    private function createMinimalistStarter(string $userSub): PlayerCharacter
    {
        return PlayerCharacter::query()->create([
            'id' => strtoupper((string) Str::ulid()),
            'user_sub' => $userSub,
            'name' => self::DEFAULT_NAME,
            'is_active' => true,
            'visibility_profile' => $this->visibilityFromTemplate('ordinary'),
            'identity_card' => $this->defaultIdentityCard(),
        ]);
    }

    /**
     * @return array{race: string, body_type: string, appearance_notes: string, visible_equipment: list<mixed>}
     */
    private function visibilityFromTemplate(string $templateKey): array
    {
        $tpl = self::APPEARANCE_TEMPLATES[$templateKey] ?? self::APPEARANCE_TEMPLATES['ordinary'];

        return [
            'race' => $tpl['race'],
            'body_type' => $tpl['body_type'],
            'appearance_notes' => $tpl['appearance_notes'],
            'visible_equipment' => [],
        ];
    }

    /**
     * @return array{
     *     names: list<mixed>,
     *     origins: list<array{value: string, status: string, recorded_at: string, note: string}>,
     *     titles: list<mixed>,
     *     skills: list<mixed>,
     *     passives: list<mixed>,
     *     items: list<mixed>,
     *     backstory: string
     * }
     */
    private function defaultIdentityCard(): array
    {
        return [
            'names' => [],
            'origins' => [
                [
                    'value' => '旅人',
                    'status' => PlayerCharacter::STATUS_CONFIRMED,
                    'recorded_at' => Carbon::now('UTC')->toIso8601String(),
                    'note' => '初入世界的起始身分',
                ],
            ],
            'titles' => [],
            'skills' => [],
            'passives' => [],
            'items' => [],
            'backstory' => '',
        ];
    }
}
