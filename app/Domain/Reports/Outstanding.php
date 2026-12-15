<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\PostingEngine;
use App\Enums\BillRefType;
use App\Enums\PartyType;
use App\Models\BillReference;
use App\Models\Ledger;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Customer / supplier outstanding with ageing (module 16), and bill-wise detail (module 17 #9–11).
 * mode: customer | supplier | bills
 */
class Outstanding extends Report
{
    public function __construct(private readonly LedgerBalances $balances, private readonly PostingEngine $posting, private readonly string $mode = 'customer') {}

    public function key(): string
    {
        return match ($this->mode) {
            'supplier' => 'outstanding-supplier', 'bills' => 'bill-wise', default => 'outstanding-customer',
        };
    }

    public function title(): string
    {
        return match ($this->mode) {
            'supplier' => 'Supplier Outstanding', 'bills' => 'Bill-wise Outstanding', default => 'Customer Outstanding',
        };
    }

    public function columns(array $filters): array
    {
        if ($this->mode === 'bills') {
            return [
                ['key' => 'party', 'label' => 'Party', 'type' => 'text'],
                ['key' => 'bill_no', 'label' => 'Bill No', 'type' => 'text'],
                ['key' => 'bill_date', 'label' => 'Bill Date', 'type' => 'date'],
                ['key' => 'due_date', 'label' => 'Due Date', 'type' => 'date'],
                ['key' => 'amount', 'label' => 'Bill Amount', 'type' => 'money'],
                ['key' => 'pending', 'label' => 'Pending', 'type' => 'money'],
                ['key' => 'overdue_days', 'label' => 'Overdue Days', 'type' => 'int'],
            ];
        }

        return [
            ['key' => 'party', 'label' => 'Party', 'type' => 'text'],
            ['key' => 'mobile', 'label' => 'Mobile', 'type' => 'text'],
            ['key' => 'balance', 'label' => 'Outstanding', 'type' => 'money'],
            ['key' => 'age_0_30', 'label' => '0-30 days', 'type' => 'money'],
            ['key' => 'age_31_60', 'label' => '31-60', 'type' => 'money'],
            ['key' => 'age_61_90', 'label' => '61-90', 'type' => 'money'],
            ['key' => 'age_90', 'label' => '90+', 'type' => 'money'],
            ['key' => 'on_account', 'label' => 'Unallocated', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $asOf = CarbonImmutable::parse($f['to'])->min(CarbonImmutable::today()); // age as of today when the period runs into the future
        $type = $this->mode === 'supplier' ? PartyType::Supplier : PartyType::Customer;
        $parties = Ledger::query()
            ->when($this->mode !== 'bills', fn ($q) => $q->where('party_type', $type->value))
            ->when($this->mode === 'bills', fn ($q) => $q->whereNotNull('party_type'))
            ->when(! empty($f['party_id']), fn ($q) => $q->whereKey((int) $f['party_id']))
            ->orderBy('name')->get();
        $closing = $this->balances->closing($f['to'], $parties->pluck('id')->all());

        $bills = BillReference::query()->with('ledger')->whereIn('ledger_id', $parties->pluck('id'))
            ->where('ref_type', BillRefType::New->value)->where('bill_date', '<=', $f['to'])->orderBy('bill_date')->get();

        if ($this->mode === 'bills') {
            $rows = [];
            foreach ($bills as $b) {
                $pending = $this->posting->outstanding($b);
                if (! $pending->isPositive()) {
                    continue;
                }
                $rows[] = [
                    'party' => $b->ledger->name, 'ledger_id' => $b->ledger_id, 'bill_no' => $b->bill_no, 'bill_date' => $b->bill_date->toDateString(),
                    'due_date' => $b->due_date?->toDateString(), 'amount' => $b->amount, 'pending' => Money::str($pending), 'dr_cr' => $b->dr_cr->value,
                    'overdue_days' => $b->due_date && $b->due_date->lessThan($asOf) ? (int) $b->due_date->diffInDays($asOf) : 0,
                    'voucher_id' => $b->voucher_id,
                ];
            }

            return [$rows, self::totalsOf($rows, ['pending'])];
        }

        $rows = [];
        foreach ($parties as $p) {
            $signed = $closing[$p->id] ?? BigDecimal::zero();
            $bal = $type === PartyType::Customer ? $signed : $signed->negated();
            if ($bal->isZero()) {
                continue;
            }
            $ages = ['age_0_30' => BigDecimal::zero(), 'age_31_60' => BigDecimal::zero(), 'age_61_90' => BigDecimal::zero(), 'age_90' => BigDecimal::zero()];
            $billed = BigDecimal::zero();
            foreach ($bills->where('ledger_id', $p->id) as $b) {
                $pending = $this->posting->outstanding($b);
                if (! $pending->isPositive()) {
                    continue;
                }
                $billed = $billed->plus($pending);
                $days = (int) ($b->due_date ?? $b->bill_date)->diffInDays($asOf, false);
                $bucket = $days <= 30 ? 'age_0_30' : ($days <= 60 ? 'age_31_60' : ($days <= 90 ? 'age_61_90' : 'age_90'));
                $ages[$bucket] = $ages[$bucket]->plus($pending);
            }
            $rows[] = [
                'ledger_id' => $p->id, 'party' => $p->name, 'mobile' => $p->mobile, 'balance' => Money::str($bal),
                'age_0_30' => Money::str($ages['age_0_30']), 'age_31_60' => Money::str($ages['age_31_60']),
                'age_61_90' => Money::str($ages['age_61_90']), 'age_90' => Money::str($ages['age_90']),
                'on_account' => Money::str($bal->minus($billed)),
            ];
        }

        return [$rows, self::totalsOf($rows, ['balance', 'age_0_30', 'age_31_60', 'age_61_90', 'age_90', 'on_account'])];
    }
}
