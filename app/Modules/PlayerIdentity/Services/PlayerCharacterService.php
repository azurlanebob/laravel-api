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
    public function __construct(
        private readonly OtlpTracer $tracer,
    ) {}

    /**
     * List all characters belonging to a user, provisioning a minimalist "旅人" starter if none exist.
     *
     * @return array{data: list<array<string, mixed>>, active_character_id: string}
     */
    public function listCharacters(string $userSub, string $defaultName = '無名旅人'): array
    {
        return $this->tracer->traceChild(
            'tidb.player_characters.list',
            ['db.system' => 'mysql', 'db.operation' => 'SELECT', 'db.sql.table' => 'player_characters'],
            function () use ($userSub, $defaultName): array {
                $characters = PlayerCharacter::query()
                    ->where('user_sub', $userSub)
                    ->orderByDesc('is_active')
                    ->orderBy('created_at')
                    ->get();

                if ($characters->isEmpty()) {
                    $starter = $this->createMinimalistStarter($userSub, $defaultName);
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
     * Create a new character for the user and optionally activate it.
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

                $visibility = $this->normalizeVisibilityProfile($input['visibility_profile'] ?? [], $this->defaultVisibilityProfile());
                $identityCard = $this->normalizeIdentityCard($input['identity_card'] ?? [], $this->defaultIdentityCard());
                $name = mb_substr(trim((string) ($input['name'] ?? '無名旅人')), 0, 64);
                if ($name === '') {
                    $name = '無名旅人';
                }

                $character = DB::transaction(function () use ($userSub, $name, $shouldActivate, $visibility, $identityCard): PlayerCharacter {
                    if ($shouldActivate) {
                        PlayerCharacter::query()
                            ->where('user_sub', $userSub)
                            ->update(['is_active' => false]);
                    }

                    return PlayerCharacter::query()->create([
                        'id' => strtoupper((string) Str::ulid()),
                        'user_sub' => $userSub,
                        'name' => $name,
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
     * Update an existing character's name, visibility profile, or identity card.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateCharacter(string $userSub, string $characterId, array $input): array
    {
        return $this->tracer->traceChild(
            'tidb.player_characters.update',
            ['db.system' => 'mysql', 'db.operation' => 'UPDATE', 'db.sql.table' => 'player_characters'],
            function () use ($userSub, $characterId, $input): array {
                $character = $this->findOwnedCharacterOrFail($userSub, $characterId);

                if (array_key_exists('name', $input)) {
                    $name = mb_substr(trim((string) $input['name']), 0, 64);
                    if ($name !== '') {
                        $character->name = $name;
                    }
                }

                if (isset($input['visibility_profile']) && is_array($input['visibility_profile'])) {
                    $existingVis = is_array($character->visibility_profile)
                        ? $character->visibility_profile
                        : $this->defaultVisibilityProfile();
                    $character->visibility_profile = $this->normalizeVisibilityProfile($input['visibility_profile'], $existingVis);
                }

                if (isset($input['identity_card']) && is_array($input['identity_card'])) {
                    $existingCard = is_array($character->identity_card)
                        ? $character->identity_card
                        : $this->defaultIdentityCard();
                    $character->identity_card = $this->normalizeIdentityCard($input['identity_card'], $existingCard);
                }

                $character->save();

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

    private function createMinimalistStarter(string $userSub, string $defaultName): PlayerCharacter
    {
        $name = mb_substr(trim($defaultName), 0, 64);
        if ($name === '') {
            $name = '無名旅人';
        }

        return PlayerCharacter::query()->create([
            'id' => strtoupper((string) Str::ulid()),
            'user_sub' => $userSub,
            'name' => $name,
            'is_active' => true,
            'visibility_profile' => $this->defaultVisibilityProfile(),
            'identity_card' => $this->defaultIdentityCard(),
        ]);
    }

    /**
     * @return array{race: string, body_type: string, appearance_notes: string, visible_equipment: list<string>}
     */
    private function defaultVisibilityProfile(): array
    {
        return [
            'race' => '人類',
            'body_type' => '',
            'appearance_notes' => '',
            'visible_equipment' => [],
        ];
    }

    /**
     * @return array{origins: list<string>, titles: list<string>, skills: list<string>, passives: list<string>, items: list<string>, backstory: string}
     */
    private function defaultIdentityCard(): array
    {
        return [
            'origins' => ['旅人'],
            'titles' => [],
            'skills' => [],
            'passives' => [],
            'items' => [],
            'backstory' => '',
        ];
    }

    /**
     * @param  mixed  $patch
     * @param  array<string, mixed>  $base
     * @return array{race: string, body_type: string, appearance_notes: string, visible_equipment: list<string>}
     */
    private function normalizeVisibilityProfile(mixed $patch, array $base): array
    {
        $in = is_array($patch) ? $patch : [];
        $merged = array_merge($base, $in);

        $race = mb_substr(trim((string) ($merged['race'] ?? '人類')), 0, 64);
        if ($race === '') {
            $race = '人類';
        }

        return [
            'race' => $race,
            'body_type' => mb_substr(trim((string) ($merged['body_type'] ?? '')), 0, 64),
            'appearance_notes' => mb_substr(trim((string) ($merged['appearance_notes'] ?? '')), 0, 300),
            'visible_equipment' => $this->normalizeTags($merged['visible_equipment'] ?? [], 20, 64),
        ];
    }

    /**
     * @param  mixed  $patch
     * @param  array<string, mixed>  $base
     * @return array{origins: list<string>, titles: list<string>, skills: list<string>, passives: list<string>, items: list<string>, backstory: string}
     */
    private function normalizeIdentityCard(mixed $patch, array $base): array
    {
        $in = is_array($patch) ? $patch : [];
        $merged = array_merge($base, $in);

        return [
            'origins' => $this->normalizeTags($merged['origins'] ?? [], 20, 64),
            'titles' => $this->normalizeTags($merged['titles'] ?? [], 20, 64),
            'skills' => $this->normalizeTags($merged['skills'] ?? [], 30, 64),
            'passives' => $this->normalizeTags($merged['passives'] ?? [], 30, 64),
            'items' => $this->normalizeTags($merged['items'] ?? [], 30, 64),
            'backstory' => mb_substr(trim((string) ($merged['backstory'] ?? '')), 0, 1000),
        ];
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    private function normalizeTags(mixed $raw, int $maxCount, int $maxLength): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $seen = [];
        $out = [];
        foreach ($raw as $item) {
            $clean = mb_substr(trim((string) $item), 0, $maxLength);
            if ($clean === '' || isset($seen[$clean])) {
                continue;
            }
            $seen[$clean] = true;
            $out[] = $clean;
            if (count($out) >= $maxCount) {
                break;
            }
        }

        return $out;
    }
}
