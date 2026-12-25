<?php

declare(strict_types=1);

namespace App\Domain\Purchases;

use App\Actions\Masters\LedgerActions;
use App\Enums\GroupNature;
use App\Enums\VoucherType;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\VoucherItem;
use Illuminate\Support\Collection;

/**
 * Loading, freight, packing and the like on a supplier's bill are costs, not products (module 29, T-273): this finds
 * the expense ledger each one is booked to.
 */
final class ChargeLedgers
{
    /** Ledger that is made when the company has none of the kind => the words that mean it on a bill or in a ledger name. */
    private const KINDS = [
        'Loading & Unloading Charges' => 'loading|unloading|labou?r|hamali|mazdoori|coolie|handling|crane',
        'Packing Charges' => 'packing|packaging|p f',
        'Freight & Forwarding Charges' => 'freight|forw[ao]r?ding|fwd|cartage|carting|transport|transportation|courier|delivery|postage|shipping|lorry',
        'Insurance Charges' => 'insurance|transit',
    ];

    private const OTHER = 'Other Purchase Charges';

    /** Words that do not change what the charge is. */
    private const FILLER = 'charges?|chrgs?|chgs?|expenses?|exp|amounts?|amt|and|on|of|for|by|inwards?|purchases?|accounts?|a c|paid|other';

    public function __construct(private readonly LedgerActions $ledgers) {}

    /** Whether a line of the item table is a charge: its name has only such words, and its code is no goods code. */
    public static function isCharge(string $name, ?string $hsn): bool
    {
        return ($hsn === null || str_starts_with($hsn, '99') || preg_match('/charge|expense/i', $name) === 1) && self::kind($name) !== null;
    }

    /** The ledger this supplier's charge was booked to last time. */
    public function booked(string $name, ?Ledger $supplier): ?Ledger
    {
        if ($supplier === null) {
            return null;
        }
        $before = VoucherItem::query()->whereNull('product_id')->whereNotNull('ledger_id')->where('description', $name)
            ->whereHas('voucher', fn ($q) => $q->where('voucher_type', VoucherType::Purchase->value)->where('party_ledger_id', $supplier->id))
            ->latest('id')->first();

        return $before === null ? null : $this->all()->firstWhere('id', $before->ledger_id);
    }

    /** Name of the ledger for a charge: the one used before, one of that name or kind, else the name of a new one. */
    public function suggest(string $name, ?Ledger $supplier): string
    {
        $booked = $this->booked($name, $supplier);
        if ($booked !== null) {
            return $booked->name;
        }
        $ledgers = $this->all()->reject(fn (Ledger $l): bool => $l->is_system);
        $kind = self::kind($name);
        $found = $ledgers->first(fn (Ledger $l): bool => self::words($l->name) === self::words($name))
            ?? ($kind === null ? null : $ledgers->first(fn (Ledger $l): bool => self::kind($l->name) === $kind));

        return $found->name ?? $kind ?? self::OTHER;
    }

    /** The expense ledger of that name, added under Direct Expenses when there is none. */
    public function findOrCreate(string $name): Ledger
    {
        return Ledger::query()->where('name', $name)->first()
            ?? $this->ledgers->save(['name' => $name, 'group_id' => AccountGroup::idForKey('direct_expenses')]);
    }

    /** Ledgers a charge can be booked to. @return Collection<int, Ledger> */
    public function all(): Collection
    {
        return Ledger::query()->where('is_active', true)->whereNull('party_type')
            ->whereIn('group_id', AccountGroup::query()->where('nature', GroupNature::Expense->value)->select('id'))
            ->orderBy('name')->get()->toBase();
    }

    /** Null when the name has a word that is not about a charge: "Packing machine" is a product. */
    private static function kind(string $name): ?string
    {
        $words = self::words($name);
        $any = implode('|', self::KINDS);
        if ($words === '' || trim((string) preg_replace('/\b(?:'.$any.')\b/', ' ', $words)) !== '') {
            return null;
        }
        foreach (self::KINDS as $kind => $pattern) {
            if (preg_match('/\b(?:'.$pattern.')\b/', $words) === 1) {
                return $kind;
            }
        }

        return null;
    }

    private static function words(string $name): string
    {
        $plain = trim((string) preg_replace('/[^\p{L}\p{M}]+/u', ' ', mb_strtolower($name)));

        return trim((string) preg_replace(['/\b(?:'.self::FILLER.')\b/', '/\s+/'], ' ', $plain));
    }
}
