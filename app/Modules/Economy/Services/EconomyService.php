<?php

declare(strict_types=1);

namespace App\Modules\Economy\Services;

use App\Modules\Economy\Models\Currency;
use App\Modules\Economy\Models\InventoryItem;
use App\Modules\Economy\Models\ItemTemplate;
use App\Modules\Economy\Models\Wallet;
use App\Modules\PlayerIdentity\Models\PlayerCharacter;
use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use App\Modules\World\Services\WorldPackService;
use App\Support\Tracing\OtlpTracer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class EconomyService
{
    public function __construct(
        private readonly OtlpTracer $tracer,
        private readonly ?WorldPackService $worldPacks = null,
    ) {}

    /**
     * List active currencies defined for a world (empty list for currency-less worlds).
     *
     * @return list<array<string, mixed>>
     */
    public function listWorldCurrencies(string $worldId = World::DEFAULT_WORLD_ID): array
    {
        $cleanWorldId = trim($worldId) !== '' ? trim($worldId) : World::DEFAULT_WORLD_ID;
        if (! Schema::hasTable('currencies')) {
            return [];
        }

        return Currency::query()
            ->where('world_id', $cleanWorldId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->map(static fn (Currency $c): array => $c->toContractArray())
            ->values()
            ->all();
    }

    /**
     * Provision starter wallet balance and inventory items for a newly created character.
     *
     * @param  array<string, mixed>  $creationPolicy
     * @param  list<string>  $visibleEquipmentLabels
     */
    public function provisionStarterAssetsForCharacter(
        PlayerCharacter $character,
        array $creationPolicy,
        array $visibleEquipmentLabels,
        int $starTs,
    ): void {
        if (! Schema::hasTable('currencies') || ! Schema::hasTable('wallets') || ! Schema::hasTable('inventories')) {
            return;
        }

        $worldId = (string) ($character->world_id ?: World::DEFAULT_WORLD_ID);
        $pack = $this->worldPacks?->getInternalWorldPack($worldId);
        $rawPolicy = is_array($pack['starting_character_policy'] ?? null)
            ? $pack['starting_character_policy']
            : [];

        $defaultCurrencyId = trim((string) ($creationPolicy['default_currency_id'] ?? $rawPolicy['default_currency_id'] ?? ''));
        $currency = null;
        if ($defaultCurrencyId !== '') {
            $currency = Currency::query()
                ->where('world_id', $worldId)
                ->where('id', $defaultCurrencyId)
                ->where('is_active', true)
                ->first();
        }
        if ($currency === null) {
            $currency = Currency::query()
                ->where('world_id', $worldId)
                ->where('is_default', true)
                ->where('is_active', true)
                ->first();
        }

        if ($currency !== null) {
            $startingBalance = max(0, (int) ($creationPolicy['default_starting_balance'] ?? $rawPolicy['default_starting_balance'] ?? 50));
            $exists = Wallet::query()
                ->where('world_id', $worldId)
                ->where('owner_type', Wallet::OWNER_CHARACTER)
                ->where('owner_id', $character->id)
                ->where('currency_id', $currency->id)
                ->exists();

            if (! $exists) {
                Wallet::query()->create([
                    'id' => strtoupper((string) Str::ulid()),
                    'world_id' => $worldId,
                    'owner_type' => Wallet::OWNER_CHARACTER,
                    'owner_id' => $character->id,
                    'currency_id' => $currency->id,
                    'balance' => $startingBalance,
                    'updated_star_timestamp' => $starTs,
                ]);
            }
        }

        if ($visibleEquipmentLabels === []) {
            return;
        }

        $templates = ItemTemplate::query()
            ->where('world_id', $worldId)
            ->get();

        // Build whitelist key->label map from WorldPack starting_character_policy
        $labelToKey = [];
        $whitelist = is_array($rawPolicy['visible_equipment_whitelist'] ?? null) ? $rawPolicy['visible_equipment_whitelist'] : [];
        foreach ($whitelist as $item) {
            if (is_array($item) && ! empty($item['key'])) {
                $k = trim((string) $item['key']);
                $lbl = trim((string) ($item['label'] ?? $k));
                $labelToKey[mb_strtolower($lbl)] = $k;
                $labelToKey[mb_strtolower($k)] = $k;
            }
        }

        foreach ($visibleEquipmentLabels as $label) {
            $cleanLabel = trim($label);
            if ($cleanLabel === '') {
                continue;
            }
            $matchedTemplate = $this->matchTemplateByLabel($templates->all(), $cleanLabel, $labelToKey[mb_strtolower($cleanLabel)] ?? null);
            InventoryItem::query()->create([
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => $worldId,
                'owner_type' => InventoryItem::OWNER_CHARACTER,
                'owner_id' => $character->id,
                'template_id' => $matchedTemplate?->id,
                'custom_name' => $matchedTemplate ? $matchedTemplate->canonical_name : $cleanLabel,
                'original_name' => $cleanLabel,
                'source_locale' => 'zh-TW',
                'translations' => $matchedTemplate
                    ? ($matchedTemplate->translations ?? ['en' => $matchedTemplate->canonical_name, 'zh-TW' => $cleanLabel])
                    : ['zh-TW' => $cleanLabel],
                'category' => $matchedTemplate ? $matchedTemplate->category : 'narrative',
                'quantity' => 1,
                'item_status' => InventoryItem::STATUS_EQUIPPED,
                'instance_stats' => [],
                'acquired_star_timestamp' => $starTs,
                'updated_star_timestamp' => $starTs,
                'is_trackable' => $matchedTemplate ? $matchedTemplate->is_trackable : true,
                'condition_score' => 100,
            ]);
        }
    }

    /**
     * Provision Layer-1-validated starter wallet, gold bars, promissory notes, equipped gear,
     * and carried satchel items for an advanced narrative character creation.
     *
     * @param  array<string, mixed>  $creationPolicy
     * @param  list<array<string, mixed>>  $equippedItems
     * @param  list<array<string, mixed>>  $carriedItems
     * @param  list<array<string, mixed>>  $wealthNotes
     */
    public function provisionAdvancedStarterAssets(
        PlayerCharacter $character,
        array $creationPolicy,
        int $walletCopper,
        int $goldBars,
        array $wealthNotes,
        array $equippedItems,
        array $carriedItems,
        int $starTs,
        string $locale = 'zh-TW',
    ): void {
        if (! Schema::hasTable('currencies') || ! Schema::hasTable('wallets') || ! Schema::hasTable('inventories')) {
            return;
        }

        $worldId = (string) ($character->world_id ?: World::DEFAULT_WORLD_ID);
        $pack = $this->worldPacks?->getInternalWorldPack($worldId);
        $rawPolicy = is_array($pack['starting_character_policy'] ?? null)
            ? $pack['starting_character_policy']
            : [];

        $defaultCurrencyId = trim((string) ($creationPolicy['default_currency_id'] ?? $rawPolicy['default_currency_id'] ?? ''));
        $currency = null;
        if ($defaultCurrencyId !== '') {
            $currency = Currency::query()
                ->where('world_id', $worldId)
                ->where('id', $defaultCurrencyId)
                ->where('is_active', true)
                ->first();
        }
        if ($currency === null) {
            $currency = Currency::query()
                ->where('world_id', $worldId)
                ->where('is_default', true)
                ->where('is_active', true)
                ->first();
        }

        if ($currency !== null) {
            Wallet::query()->create([
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => $worldId,
                'owner_type' => Wallet::OWNER_CHARACTER,
                'owner_id' => $character->id,
                'currency_id' => $currency->id,
                'balance' => max(0, $walletCopper),
                'updated_star_timestamp' => $starTs,
            ]);
        }

        $templates = ItemTemplate::query()
            ->where('world_id', $worldId)
            ->get();
        $goldBarTpl = $templates->firstWhere('code', 'gold_bar');

        if ($goldBars > 0) {
            InventoryItem::query()->create([
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => $worldId,
                'owner_type' => InventoryItem::OWNER_CHARACTER,
                'owner_id' => $character->id,
                'template_id' => $goldBarTpl?->id,
                'custom_name' => $goldBarTpl ? $goldBarTpl->canonical_name : 'Gold Bar',
                'original_name' => '金塊',
                'source_locale' => $locale,
                'translations' => $goldBarTpl
                    ? ($goldBarTpl->translations ?? ['en' => 'Gold Bar', 'zh-TW' => '金塊'])
                    : ['en' => 'Gold Bar', 'zh-TW' => '金塊'],
                'category' => 'currency_item',
                'quantity' => $goldBars,
                'item_status' => InventoryItem::STATUS_INTACT,
                'instance_stats' => [],
                'acquired_star_timestamp' => $starTs,
                'updated_star_timestamp' => $starTs,
                'is_trackable' => true,
                'condition_score' => 100,
            ]);
        }

        foreach ($wealthNotes as $note) {
            $noteName = trim((string) ($note['name'] ?? ''));
            $noteNameEN = trim((string) ($note['name_en'] ?? $noteName));
            $faceValue = max(0, (int) ($note['value_copper'] ?? 0));
            if ($noteName === '') {
                continue;
            }
            $tr = is_array($note['translations'] ?? null) ? $note['translations'] : [];
            $tr['en'] = $noteNameEN !== '' ? $noteNameEN : $noteName;
            $tr[$locale] = $noteName;

            InventoryItem::query()->create([
                'id' => strtoupper((string) Str::ulid()),
                'world_id' => $worldId,
                'owner_type' => InventoryItem::OWNER_CHARACTER,
                'owner_id' => $character->id,
                'template_id' => null,
                'custom_name' => $tr['en'],
                'original_name' => $noteName,
                'source_locale' => $locale,
                'translations' => $tr,
                'category' => 'currency_item',
                'quantity' => 1,
                'item_status' => InventoryItem::STATUS_INTACT,
                'instance_stats' => $faceValue > 0 ? ['face_value_copper' => $faceValue] : [],
                'acquired_star_timestamp' => $starTs,
                'updated_star_timestamp' => $starTs,
                'is_trackable' => true,
                'condition_score' => 100,
            ]);
        }

        $insertGear = function (array $items, string $status) use ($worldId, $character, $templates, $starTs, $locale): void {
            foreach ($items as $item) {
                $name = trim((string) ($item['name'] ?? ''));
                $nameEN = trim((string) ($item['name_en'] ?? $name));
                if ($name === '') {
                    continue;
                }
                $matched = $this->matchTemplateByLabel($templates->all(), $name, null)
                    ?? $this->matchTemplateByLabel($templates->all(), $nameEN, null);
                // Only link a template if its rarity_tier satisfies Tier 1 starter constraints
                if ($matched !== null && (int) $matched->rarity_tier > 1) {
                    $matched = null;
                }
                $tr = is_array($item['translations'] ?? null) ? $item['translations'] : [];
                $tr['en'] = $nameEN !== '' ? $nameEN : $name;
                $tr[$locale] = $name;

                InventoryItem::query()->create([
                    'id' => strtoupper((string) Str::ulid()),
                    'world_id' => $worldId,
                    'owner_type' => InventoryItem::OWNER_CHARACTER,
                    'owner_id' => $character->id,
                    'template_id' => $matched?->id,
                    'custom_name' => $matched ? $matched->canonical_name : $tr['en'],
                    'original_name' => $name,
                    'source_locale' => $locale,
                    'translations' => $matched ? array_merge($matched->translations ?? [], $tr) : $tr,
                    'category' => (string) ($item['category'] ?? ($matched?->category ?? 'narrative')),
                    'quantity' => 1,
                    'item_status' => $status,
                    'instance_stats' => ! empty($item['was_downgraded'])
                        ? ['starter_tier' => 1, 'downgraded' => true]
                        : ['starter_tier' => 1],
                    'acquired_star_timestamp' => $starTs,
                    'updated_star_timestamp' => $starTs,
                    'is_trackable' => true,
                    'condition_score' => 100,
                ]);
            }
        };

        $insertGear($equippedItems, InventoryItem::STATUS_EQUIPPED);
        $insertGear($carriedItems, InventoryItem::STATUS_INTACT);
    }

    /**
     * Fetch read-only wallets and inventories strictly for an owned player character (never NPCs).
     *
     * @return array<string, mixed>
     */
    public function getCharacterAssets(string $userSub, string $characterId): array
    {
        $character = PlayerCharacter::query()
            ->where('id', $characterId)
            ->where('user_sub', $userSub)
            ->first();

        if ($character === null) {
            throw (new ModelNotFoundException)->setModel(PlayerCharacter::class, [$characterId]);
        }

        return $this->tracer->traceChild(
            'tidb.economy.character_assets',
            ['db.system' => 'mysql', 'db.operation' => 'SELECT', 'character_id' => $characterId],
            function () use ($character): array {
                $worldId = (string) ($character->world_id ?: World::DEFAULT_WORLD_ID);
                $assets = $this->loadAssetsForCharacters([$character->id], $worldId)[$character->id] ?? [
                    'wallets' => [],
                    'inventories' => [],
                ];

                return [
                    'character_id' => (string) $character->id,
                    'world_id' => $worldId,
                    'currencies' => $this->listWorldCurrencies($worldId),
                    'wallets' => $assets['wallets'],
                    'inventories' => $assets['inventories'],
                ];
            },
        );
    }

    /**
     * Enrich a list of PlayerCharacter contract arrays with read-only wallets & inventories.
     *
     * @param  list<array<string, mixed>>  $contracts
     * @return list<array<string, mixed>>
     */
    public function attachAssetsToCharacters(array $contracts, string $worldId = World::DEFAULT_WORLD_ID): array
    {
        if ($contracts === [] || ! Schema::hasTable('wallets') || ! Schema::hasTable('inventories')) {
            return $contracts;
        }

        $ids = array_values(array_filter(array_map(
            static fn (array $c): string => (string) ($c['id'] ?? ''),
            $contracts,
        )));
        if ($ids === []) {
            return $contracts;
        }

        $assetsByChar = $this->loadAssetsForCharacters($ids, $worldId);

        foreach ($contracts as &$c) {
            $cid = (string) ($c['id'] ?? '');
            $assets = $assetsByChar[$cid] ?? ['wallets' => [], 'inventories' => []];
            $c['wallets'] = $assets['wallets'];
            $c['inventories'] = $assets['inventories'];

            // When inventories has entries, keep visibility_profile.visible_equipment aligned (Single Source of Truth)
            if ($assets['inventories'] !== []) {
                $equipped = [];
                foreach ($assets['inventories'] as $inv) {
                    if (($inv['item_status'] ?? '') === InventoryItem::STATUS_EQUIPPED) {
                        $label = (string) ($inv['translations']['zh-TW'] ?? $inv['original_name'] ?? $inv['canonical_name'] ?? '');
                        if ($label !== '') {
                            $equipped[] = [
                                'value' => $label,
                                'status' => PlayerCharacter::STATUS_CONFIRMED,
                                'recorded_at' => null,
                                'recorded_star_time' => $inv['acquired_star_time'] ?? null,
                                'note' => '行囊裝備',
                            ];
                        }
                    }
                }
                if ($equipped !== [] && isset($c['visibility_profile']) && is_array($c['visibility_profile'])) {
                    $c['visibility_profile']['visible_equipment'] = $equipped;
                }
            }
        }
        unset($c);

        return $contracts;
    }

    /**
     * @param  list<string>  $characterIds
     * @return array<string, array{wallets: list<array<string, mixed>>, inventories: list<array<string, mixed>>}>
     */
    private function loadAssetsForCharacters(array $characterIds, string $worldId): array
    {
        $out = [];
        foreach ($characterIds as $cid) {
            $out[$cid] = ['wallets' => [], 'inventories' => []];
        }

        if (! Schema::hasTable('currencies') || ! Schema::hasTable('wallets') || ! Schema::hasTable('inventories')) {
            return $out;
        }

        $currencies = Currency::query()
            ->where('world_id', $worldId)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $wallets = Wallet::query()
            ->where('world_id', $worldId)
            ->where('owner_type', Wallet::OWNER_CHARACTER)
            ->whereIn('owner_id', $characterIds)
            ->orderBy('currency_id')
            ->get();

        foreach ($wallets as $wallet) {
            /** @var ?Currency $currency */
            $currency = $currencies->get($wallet->currency_id);
            $out[$wallet->owner_id]['wallets'][] = $wallet->toContractArray($currency);
        }

        $templates = Schema::hasTable('item_templates')
            ? ItemTemplate::query()->where('world_id', $worldId)->get()->keyBy('id')
            : collect();

        $inventories = InventoryItem::query()
            ->where('world_id', $worldId)
            ->where('owner_type', InventoryItem::OWNER_CHARACTER)
            ->whereIn('owner_id', $characterIds)
            ->whereNull('terminated_star_timestamp')
            ->where('quantity', '>', 0)
            ->orderBy('acquired_star_timestamp')
            ->orderBy('id')
            ->get();

        foreach ($inventories as $item) {
            /** @var ?ItemTemplate $tpl */
            $tpl = $item->template_id !== null ? $templates->get($item->template_id) : null;
            $out[$item->owner_id]['inventories'][] = $item->toContractArray($tpl);
        }

        return $out;
    }

    /**
     * @param  list<ItemTemplate>  $templates
     */
    private function matchTemplateByLabel(array $templates, string $label, ?string $policyCode): ?ItemTemplate
    {
        $needle = mb_strtolower(trim($label));
        foreach ($templates as $tpl) {
            if ($policyCode !== null && mb_strtolower($tpl->code) === mb_strtolower($policyCode)) {
                return $tpl;
            }
            if (mb_strtolower($tpl->code) === $needle || mb_strtolower($tpl->canonical_name) === $needle) {
                return $tpl;
            }
            $tr = is_array($tpl->translations) ? $tpl->translations : [];
            foreach ($tr as $localized) {
                if (is_string($localized) && mb_strtolower(trim($localized)) === $needle) {
                    return $tpl;
                }
            }
        }

        return null;
    }
}
