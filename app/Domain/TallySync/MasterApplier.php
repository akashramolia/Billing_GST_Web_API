<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Actions\Masters\GroupActions;
use App\Actions\Masters\LedgerActions;
use App\Actions\Masters\ProductActions;
use App\Domain\Gst\GstinValidator;
use App\Enums\DrCr;
use App\Enums\GroupNature;
use App\Enums\PartyType;
use App\Enums\SystemLedger;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\State;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\Unit;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Saves Tally's ledgers and stock items here. A record with the same name is used, with only its empty fields filled;
 * otherwise a new one is made. After that, changes made to it in Tally follow.
 */
final class MasterApplier
{
    /** link.type of a ledger that already had its own opening balance here, which is kept. */
    private const OWN_OPENING = 'own';

    /** link.type of a service item that stands for a Tally ledger on bills without stock items. */
    public const LEDGER_ITEM = 'ledger';

    public function __construct(
        private readonly LedgerActions $ledgers,
        private readonly ProductActions $products,
        private readonly GroupActions $groups,
    ) {}

    public function apply(TallyConnection $connection, TallyNames $names, TallyLink $link): void
    {
        $id = $link->kind === TallyLink::LEDGER ? $this->ledger($connection, $names, $link) : $this->item($connection, $names, $link);
        $link->done($id);
        $names->put($link);
        if ($link->kind === TallyLink::LEDGER) {
            $this->opening($connection, $id);
        }
    }

    /** The ledger here that a Tally ledger would be linked to, before anything is saved. */
    public function match(array $d, ?PartyType $party, TallyConnection $connection): ?Ledger
    {
        $byName = self::byName(Ledger::query(), $d['name']);
        if ($byName !== null) {
            return $byName;
        }
        $key = TallyXml::key($d['name']);
        $system = match (true) {
            $key === TallyXml::key('Profit & Loss A/c') => SystemLedger::ProfitLoss,
            $key === 'cash' => SystemLedger::Cash,
            $d['tax_head'] !== null => SystemLedger::from((preg_match('/input|itc|inward|purchase|receivable/i', $d['name']) ? 'input_' : 'output_').$d['tax_head']),
            (bool) preg_match('/\bround(ed|ing)?\s*-?\s*off\b|\brounding\b/i', $d['name']) => SystemLedger::RoundOff,
            default => null,
        };
        if ($system !== null) {
            return Ledger::query()->where('system_key', $system->value)->first();
        }
        $gstin = GstinValidator::normalize($d['gstin']);
        if ($gstin === null || $party === null) {
            return null;
        }
        $same = Ledger::query()->where('gstin', $gstin)->where('party_type', $party->value)
            ->whereNotIn('id', TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::LEDGER)->whereNotNull('record_id')->select('record_id'))->limit(2)->get();

        return $same->count() === 1 ? $same->first() : null;
    }

    public static function partyType(TallyNames $names, ?string $group): ?PartyType
    {
        $keys = $names->groupKeys($group);

        return match (true) {
            in_array('sundry_debtors', $keys, true) => PartyType::Customer,
            in_array('sundry_creditors', $keys, true) => PartyType::Supplier,
            default => null,
        };
    }

    private function ledger(TallyConnection $connection, TallyNames $names, TallyLink $link): int
    {
        /** @var array<string, mixed> $d */
        $d = $link->data;
        $party = self::partyType($names, $d['parent']);
        $linked = $link->record_id !== null ? Ledger::query()->find($link->record_id) : null;
        $ledger = $linked ?? $this->match($d, $party, $connection);
        $link->amount = $d['opening'];

        if ($ledger !== null && $linked === null) {
            $shared = TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::LEDGER)->where('record_id', $ledger->id)->exists();
            $link->type = ! $shared && ! Money::of($ledger->opening_balance)->isZero() ? self::OWN_OPENING : null;
        }
        // Aristo's own ledgers (Sales, Output CGST, Cash) keep their name, group and settings.
        if ($ledger !== null && $ledger->is_system) {
            return $ledger->id;
        }

        $fields = $this->ledgerFields($d);
        if ($ledger !== null && $linked === null) {
            $fields = array_filter($fields, fn ($v, $k) => $v !== null && in_array($ledger->getAttribute($k), [null, ''], true), ARRAY_FILTER_USE_BOTH);
            if ($fields === []) {
                return $ledger->id;
            }
            if (isset($fields['gstin']) && $ledger->state_id !== null) {
                $code = State::query()->whereKey($ledger->state_id)->value('gst_code');
                if (GstinValidator::errors($fields['gstin'], $code) !== []) {
                    unset($fields['gstin']);
                }
            }

            return $this->ledgers->save($fields + ['name' => $ledger->name, 'gstin' => $ledger->gstin, 'state_id' => $ledger->state_id], $ledger, $ledger->party_type)->id;
        }

        $fields += ['name' => mb_substr($d['name'], 0, 255), 'group_id' => $this->groupId($names, $d['parent']), 'maintain_bill_by_bill' => $d['bill_wise']];
        $fields = array_filter($fields, fn ($v) => $v !== null);

        return $this->ledgers->save($fields, $ledger, $party)->id;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> only values our masters accept; the rest are left empty */
    private function ledgerFields(array $d): array
    {
        $gstin = GstinValidator::normalize($d['gstin']);
        $gstin = $gstin !== null && GstinValidator::errors($gstin) === [] ? $gstin : null;
        $state = TallyXml::state($d['state']);
        if ($gstin !== null && $state?->gst_code !== substr($gstin, 0, 2)) {
            $state = State::query()->where('gst_code', substr($gstin, 0, 2))->first() ?? $state;
        }
        $pan = strtoupper((string) $d['pan']);
        $ifsc = strtoupper((string) $d['ifsc']);

        return [
            'gstin' => $gstin,
            'state_id' => $state?->id,
            'pan' => GstinValidator::isValidPan($pan) ? $pan : null,
            'address' => $d['address'],
            'pincode' => strlen((string) $d['pincode']) === 6 ? $d['pincode'] : null,
            'mobile' => $d['mobile'] !== null ? mb_substr($d['mobile'], 0, 20) : null,
            'email' => filter_var((string) $d['email'], FILTER_VALIDATE_EMAIL) ? $d['email'] : null,
            'credit_days' => $d['credit_days'],
            'bank_account_no' => $d['bank_account_no'] !== null ? mb_substr($d['bank_account_no'], 0, 40) : null,
            'ifsc' => preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc) ? $ifsc : null,
        ];
    }

    /** Opening balance here = the openings of every Tally ledger linked to it (Tally may have "CGST 9%" and "CGST 2.5%"). */
    private function opening(TallyConnection $connection, int $ledgerId): void
    {
        if (! $connection->setting('openings', false)) {
            return;
        }
        $links = TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::LEDGER)->where('record_id', $ledgerId)->get(['type', 'amount']);
        if ($links->contains('type', self::OWN_OPENING)) {
            return;
        }
        $sum = Money::sum($links->pluck('amount'));
        $ledger = Ledger::query()->findOrFail($ledgerId);
        // Tally writes a debit as a negative amount.
        if (! $ledger->signedOpening()->isEqualTo($sum->negated())) {
            $ledger->opening_balance = Money::str($sum->abs());
            $ledger->opening_type = $sum->isPositive() ? DrCr::Cr : DrCr::Dr;
            $ledger->save();
        }
    }

    public function groupId(TallyNames $names, ?string $name): int
    {
        $key = $name === null ? 'suspense' : TallyGroups::systemKey($name);
        if ($key !== null) {
            return AccountGroup::idForKey($key);
        }
        $row = $names->find(TallyLink::GROUP, $name);
        $link = $row !== null ? TallyLink::query()->find($row->id) : null;
        if ($link?->record_id !== null && AccountGroup::query()->whereKey($link->record_id)->exists()) {
            return $link->record_id;
        }
        $group = self::byName(AccountGroup::query(), (string) $name);
        if ($group === null) {
            $parent = $link->data['parent'] ?? TallyGroups::extraParent((string) $name);
            $debit = (bool) ($link->data['debit'] ?? false);
            $group = $this->groups->save([
                'name' => mb_substr((string) $name, 0, 255),
                'parent_id' => $parent !== null ? $this->groupId($names, $parent) : null,
                'nature' => (($link->data['revenue'] ?? false) ? ($debit ? GroupNature::Expense : GroupNature::Income) : ($debit ? GroupNature::Asset : GroupNature::Liability))->value,
                'affects_gross_profit' => $link->data['gross_profit'] ?? false,
            ]);
        }
        if ($link !== null) {
            $link->update(['record_id' => $group->id]);
            $names->put($link);
        }

        return $group->id;
    }

    private function item(TallyConnection $connection, TallyNames $names, TallyLink $link): int
    {
        /** @var array<string, mixed> $d */
        $d = $link->data;
        $linked = $link->record_id !== null ? Product::query()->find($link->record_id) : null;
        $product = $linked ?? self::byName(Product::query(), $d['name']);
        $link->type = $d['unit'];
        $hsn = $d['hsn'] !== null && preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', $d['hsn']) ? $d['hsn'] : null;

        $data = [];
        if ($product === null || $linked !== null) {
            $data = array_filter([
                'name' => mb_substr($d['name'], 0, 255), 'hsn_sac' => $hsn, 'gst_rate' => $d['gst_rate'],
                'unit_id' => $product === null ? $this->unitId($names, $d['unit']) : null,
                'type' => $product === null ? ($d['service'] ? Product::TYPE_SERVICE : Product::TYPE_GOODS) : null,
            ], fn ($v) => $v !== null);
        } elseif ($hsn !== null && $product->hsn_sac === null) {
            $data = ['hsn_sac' => $hsn];
        }
        $emptyOpening = $product === null || Money::of($product->opening_qty)->isZero();
        if ($emptyOpening && $connection->setting('openings', false) && Money::of($d['opening_qty'])->isPositive()) {
            $data += ['opening_qty' => Money::str($d['opening_qty'], 3), 'opening_rate' => Money::str($d['opening_rate'], 4)];
        }

        return $data === [] ? $product->id : $this->products->save($data, $product, anyRate: true)->id;
    }

    /** The service item that stands for a ledger on bills without stock items ("Consulting Charges"). */
    public function ledgerItem(TallyConnection $connection, int $ledgerId, string $ledgerName, string $gstRate): int
    {
        $guid = 'ledger:'.$ledgerId;
        $link = TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::ITEM)->where('tally_guid', $guid)->first();
        if ($link?->record_id !== null && Product::query()->whereKey($link->record_id)->exists()) {
            return $link->record_id;
        }
        $name = $ledgerName;
        if ($connection->purpose === TallyConnection::PURPOSE_FILE) {
            // An import forgets its links, so the next file finds the item of this ledger by its name.
            $known = Product::query()->whereIn('name', [$name, $name.' (ledger)'])->where('type', Product::TYPE_SERVICE)->orderByDesc('id')->value('id');
            if ($known !== null) {
                return (int) $known;
            }
        }
        while (Product::withTrashed()->where('name', $name)->exists()) {
            $name .= ' (ledger)';
        }
        $product = $this->products->save(['name' => $name, 'unit_id' => $this->unitId(null, null), 'gst_rate' => $gstRate, 'type' => Product::TYPE_SERVICE], anyRate: true);
        $link ??= new TallyLink(['connection_id' => $connection->id, 'kind' => TallyLink::ITEM, 'tally_guid' => $guid, 'origin' => TallyLink::FROM_TALLY]);
        $link->type = self::LEDGER_ITEM;
        $link->done($product->id);

        return $product->id;
    }

    private function unitId(?TallyNames $names, ?string $name): int
    {
        if ($name === null) {
            return (int) Unit::query()->where('code', 'NOS')->value('id');
        }
        $known = $names?->recordId(TallyLink::UNIT, $name);
        if ($known !== null) {
            return $known;
        }
        $upper = mb_strtoupper($name);
        $alias = ['NO' => 'NOS', 'NO.' => 'NOS', 'PC' => 'PCS', 'KGS' => 'KG', 'MTRS' => 'MTR', 'LTRS' => 'LTR', 'BOXES' => 'BOX', 'SETS' => 'SET'][$upper] ?? $upper;
        $unit = Unit::query()->where(fn ($q) => $q->where('code', $alias)->orWhere('name', $name))->orderByRaw('company_id IS NULL DESC')->first();
        $row = $names?->find(TallyLink::UNIT, $name);
        $link = $row !== null ? TallyLink::query()->find($row->id) : null;
        if ($unit === null) {
            $code = mb_substr($upper, 0, 10);
            for ($n = 2; Unit::query()->where('code', $code)->exists(); $n++) {
                $code = mb_substr($upper, 0, 8).$n;
            }
            $unit = Unit::query()->create(['code' => $code, 'name' => mb_substr($link->data['formal_name'] ?? $name, 0, 50), 'uqc' => 'OTH', 'decimals' => $link->data['decimals'] ?? 2]);
        }
        if ($link !== null) {
            $link->update(['record_id' => $unit->id]);
            $names?->put($link);
        }

        return $unit->id;
    }

    /**
     * The record with this name, ignoring case and spaces.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel|null
     */
    public static function byName(Builder $query, string $name): ?Model
    {
        return (clone $query)->where('name', $name)->first()
            ?? $query->whereRaw("LOWER(REPLACE(name, ' ', '')) = ?", [TallyXml::key($name)])->first();
    }
}
