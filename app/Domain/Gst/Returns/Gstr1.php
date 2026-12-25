<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstinValidator;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * GSTR-1 of a company for a period, table by table, and the file for the GST portal's offline tool (module 27).
 * Sales bills and credit notes that are posted; a cancelled bill only counts in the documents table.
 */
final class Gstr1
{
    /** Tables in return order. */
    public const TABLES = [
        'b2b' => 'B2B invoices (4A)',
        'b2cl' => 'B2C large invoices (5A)',
        'b2cs' => 'B2C small (7)',
        'cdnr' => 'Credit notes, registered (9B)',
        'cdnur' => 'Credit notes, unregistered (9B)',
        'nil' => 'Nil rated and exempt (8)',
        'hsn_b2b' => 'HSN summary, B2B (12)',
        'hsn_b2c' => 'HSN summary, B2C (12)',
        'docs' => 'Documents issued (13)',
    ];

    /** An inter-state bill to an unregistered buyer above this value goes bill by bill into table 5A. */
    private const B2CL_ABOVE = '100000';

    /** @var array<string, list<array<string, mixed>>> */
    private array $tables;

    /** @var list<string> things to correct before filing */
    private array $notes = [];

    private string $home;

    public function __construct(private readonly Company $company, private readonly ReturnPeriod $period)
    {
        if (! $company->gstin) {
            throw new DomainException('Add the GSTIN of the company first (Company settings). A GST return needs it.', 'COMPANY_WITHOUT_GSTIN');
        }
        $this->home = substr($company->gstin, 0, 2);
        $this->build();
    }

    /** @return list<array<string, mixed>> */
    public function table(string $key): array
    {
        return $this->tables[$key] ?? [];
    }

    /** @return list<string> */
    public function notes(): array
    {
        return $this->notes;
    }

    /** Tables this return has: the IFF carries only B2B bills and notes. @return array<string, string> */
    public function tables(): array
    {
        return $this->period->type === 'iff' ? array_intersect_key(self::TABLES, ['b2b' => 1, 'cdnr' => 1]) : self::TABLES;
    }

    private function build(): void
    {
        $this->tables = array_fill_keys(array_keys(self::TABLES), []);
        $vouchers = Voucher::query()->with(['items.product', 'items.unit', 'placeOfSupply', 'party.state', 'originalVoucher.placeOfSupply'])
            ->where('status', VoucherStatus::Posted->value)
            ->whereIn('voucher_type', [VoucherType::Sales->value, VoucherType::CreditNote->value])
            ->whereBetween('date', [$this->period->from->toDateString(), $this->period->to->toDateString()])
            ->orderBy('date')->orderBy('id')->get();
        $b2cs = $nil = $hsn = [];
        $noHsn = $badGstin = $noState = [];
        $online = $vouchers->whereNotNull('sales_channel');

        foreach ($vouchers as $v) {
            $isNote = $v->voucher_type === VoucherType::CreditNote;
            $gstin = self::gstin($v);
            if ($gstin !== null && ! GstinValidator::hasValidChecksum($gstin)) {
                $badGstin[] = $v->voucher_number;
            }
            $pos = $v->placeOfSupply?->gst_code;
            if ($pos === null) {
                $pos = $this->home;
                $noState[] = $v->voucher_number;
            }
            $large = $gstin === null && $this->isLarge($isNote ? $v->originalVoucher : $v);
            $table = match (true) {
                $gstin !== null => $isNote ? 'cdnr' : 'b2b',
                $large => $isNote ? 'cdnur' : 'b2cl',
                default => 'b2cs',
            };
            if (in_array($table, ['b2b', 'cdnr'], true) && $v->date->lt($this->period->b2bFrom())) {
                $table = null; // already sent in the IFF of that month
            }
            foreach (self::byRate($v->items) as $rate => $sum) {
                if (Money::of((string) $rate)->isZero()) {
                    $supply = ($v->is_interstate ? 'INTR' : 'INTRA').($gstin !== null ? 'B2B' : 'B2C');
                    $nil[$supply] = Money::of($nil[$supply] ?? '0')->plus($isNote ? $sum['taxable']->negated() : $sum['taxable']);
                } elseif ($table === 'b2cs') {
                    $key = $pos.'|'.$rate.'|'.(int) $v->is_interstate;
                    foreach ($sum as $k => $amount) {
                        $b2cs[$key][$k] = Money::of($b2cs[$key][$k] ?? '0')->plus($isNote ? $amount->negated() : $amount);
                    }
                } elseif ($table !== null) {
                    $this->tables[$table][] = [
                        'voucher_id' => $v->id, 'voucher_type' => $v->voucher_type->value, 'gstin' => $gstin, 'party' => $v->billing_name ?? $v->party->name ?? 'Cash',
                        'number' => $v->voucher_number, 'date' => $v->date->toDateString(), 'pos' => $pos,
                        'value' => (string) $v->grand_total, 'reverse_charge' => (bool) $v->reverse_charge, 'rate' => (string) $rate,
                    ] + array_map(fn ($a): string => Money::str($a), $sum);
                }
            }
            $bucket = $gstin !== null ? 'hsn_b2b' : 'hsn_b2c';
            foreach ($v->items as $item) {
                $code = (string) ($item->hsn_sac ?: $item->product?->hsn_sac);
                if ($code === '') {
                    $noHsn[] = $v->voucher_number;
                }
                // Services are reported without a quantity.
                $service = $item->product === null || $item->product->type === 'service' || str_starts_with($code, '99');
                $uqc = $service ? 'NA' : ($item->unit->uqc ?? 'OTH');
                $key = implode('|', [$code, $uqc, Money::str($item->gst_rate)]);
                $hsn[$bucket][$key] ??= ['hsn' => $code, 'uqc' => $uqc, 'rate' => Money::str($item->gst_rate), 'qty' => '0', 'taxable' => '0', 'cgst' => '0', 'sgst' => '0', 'igst' => '0'];
                foreach (['qty' => $service ? '0' : $item->qty, 'taxable' => $item->taxable_amount, 'cgst' => $item->cgst_amount, 'sgst' => $item->sgst_amount, 'igst' => $item->igst_amount] as $k => $amount) {
                    $hsn[$bucket][$key][$k] = Money::of($hsn[$bucket][$key][$k])->plus($isNote ? Money::of($amount)->negated() : Money::of($amount));
                }
            }
        }

        ksort($b2cs);
        foreach ($b2cs as $key => $sum) {
            [$pos, $rate, $inter] = explode('|', (string) $key);
            $this->tables['b2cs'][] = ['supply' => $inter === '1' ? 'Inter-state' : 'Intra-state', 'pos' => $pos, 'rate' => $rate] + array_map(fn ($a): string => Money::str($a), $sum);
        }
        foreach (['INTRB2B' => 'Inter-state, registered', 'INTRAB2B' => 'Intra-state, registered', 'INTRB2C' => 'Inter-state, unregistered', 'INTRAB2C' => 'Intra-state, unregistered'] as $code => $label) {
            if (isset($nil[$code])) {
                $this->tables['nil'][] = ['code' => $code, 'supply' => $label, 'taxable' => Money::str($nil[$code])];
            }
        }
        foreach ($hsn as $bucket => $rows) {
            ksort($rows);
            foreach ($rows as $r) {
                $this->tables[$bucket][] = ['hsn' => $r['hsn'], 'uqc' => $r['uqc'], 'rate' => $r['rate'], 'qty' => Money::str($r['qty'], 3)]
                    + array_map(fn ($a): string => Money::str($a), array_intersect_key($r, ['taxable' => 1, 'cgst' => 1, 'sgst' => 1, 'igst' => 1]));
            }
        }
        $this->tables['docs'] = $this->documents();

        foreach ([
            'No HSN/SAC code on: ' => $this->period->type === 'iff' ? [] : $noHsn,
            'GSTIN of the customer looks wrong on: ' => $badGstin,
            'No place of supply on (counted in your own state): ' => $noState,
        ] as $text => $numbers) {
            $numbers = array_values(array_unique($numbers));
            if ($numbers !== []) {
                $more = count($numbers) - 5;
                $this->notes[] = $text.implode(', ', array_slice($numbers, 0, 5)).($more > 0 ? " and {$more} more" : '');
            }
        }
        if ($online->isNotEmpty() && $this->period->type !== 'iff') {
            $net = Money::sum($online->map(fn (Voucher $v): BigDecimal => $v->voucher_type === VoucherType::CreditNote ? Money::of($v->taxable_total)->negated() : Money::of($v->taxable_total)));
            $this->notes[] = 'Sales through '.$online->pluck('sales_channel')->unique()->map(fn (string $c): string => ucfirst($c))->sort()->implode(' and ').' ('.Money::format($net).' taxable, less returns) are in table 7. On the portal also fill table 14 (sales through e-commerce operators) and add the invoice numbers given by them to table 13; they are not in this file.';
        }
    }

    /** GSTIN printed on the bill, else the party's own. A marketplace bill (module 31) adds up sales to unregistered buyers, so it has none. */
    public static function gstin(Voucher $v): ?string
    {
        if ($v->sales_channel !== null) {
            return null;
        }

        return GstinValidator::normalize($v->billing_gstin ?: $v->party?->gstin) ?: null;
    }

    private function isLarge(?Voucher $bill): bool
    {
        // A marketplace bill is the total of many small sales, so its own total says nothing about their size.
        return $bill !== null && $bill->sales_channel === null && $bill->is_interstate && Money::of($bill->grand_total)->isGreaterThan(self::B2CL_ABOVE);
    }

    /**
     * @param  Collection<int, VoucherItem>  $items
     * @return array<string, array{taxable: BigDecimal, cgst: BigDecimal, sgst: BigDecimal, igst: BigDecimal}> GST rate => sums
     */
    public static function byRate(Collection $items): array
    {
        $out = [];
        // The key keeps its two decimals ("18.00"), so PHP never turns it into a number.
        foreach ($items->groupBy(fn (VoucherItem $i): string => Money::str($i->gst_rate)) as $rate => $lines) {
            $out[(string) $rate] = [
                'taxable' => Money::sum($lines->pluck('taxable_amount')), 'cgst' => Money::sum($lines->pluck('cgst_amount')),
                'sgst' => Money::sum($lines->pluck('sgst_amount')), 'igst' => Money::sum($lines->pluck('igst_amount')),
            ];
        }

        return $out;
    }

    /** Table 13: first and last number of every series, with the numbers in between that are cancelled or deleted. @return list<array<string, mixed>> */
    private function documents(): array
    {
        $out = [];
        foreach ([1 => ['Invoices for outward supply', VoucherType::Sales], 5 => ['Credit notes', VoucherType::CreditNote]] as $code => [$label, $type]) {
            $series = Voucher::query()->ofType($type)->whereNull('sales_channel')->whereBetween('date', [$this->period->from->toDateString(), $this->period->to->toDateString()])
                ->groupBy('series_id')->selectRaw('series_id, min(number_seq) as first_seq, max(number_seq) as last_seq')->orderBy('series_id')->toBase()->get();
            foreach ($series as $s) {
                $number = fn (int $seq): string => (string) Voucher::query()->where('series_id', $s->series_id)->where('number_seq', $seq)->value('voucher_number');
                $total = (int) $s->last_seq - (int) $s->first_seq + 1;
                $live = Voucher::query()->posted()->where('series_id', $s->series_id)->whereBetween('number_seq', [$s->first_seq, $s->last_seq])->count();
                $out[] = ['code' => $code, 'document' => $label, 'from' => $number((int) $s->first_seq), 'to' => $number((int) $s->last_seq),
                    'total' => $total, 'cancelled' => $total - $live, 'net' => $live];
            }
        }

        return $out;
    }

    public function fileName(): string
    {
        return 'GSTR1_'.$this->company->gstin.'_'.$this->period->portal().($this->period->type === 'iff' ? '_IFF' : '').'.json';
    }

    /** The file as the portal's returns offline tool writes it. */
    public function json(): string
    {
        $n = PortalJson::num(...);
        $date = fn (string $d): string => implode('-', array_reverse(explode('-', $d)));
        $tax = fn (array $r): array => $this->taxOf($r);
        $bills = function (string $table, string $list, array $keys) use ($n, $date, $tax): array {
            $out = [];
            foreach (collect($this->tables[$table])->groupBy('voucher_id') as $lines) {
                $first = $lines->first();
                $doc = [$keys[0] => $first['number'], $keys[1] => $date($first['date']), 'val' => $n($first['value'])];
                $itms = $lines->values()->map(fn (array $r): array => ['num' => (int) Money::of($r['rate'])->multipliedBy(100)->toInt() + 1, 'itm_det' => ['txval' => $n($r['taxable']), 'rt' => $n($r['rate'])] + $tax($r)])->all();
                $out[] = ['row' => $first, $list => $doc, 'itms' => $itms];
            }

            return $out;
        };
        $data = ['gstin' => $this->company->gstin, 'fp' => $this->period->portal(), 'version' => 'GST3.2.4', 'hash' => 'hash'];

        foreach (collect($bills('b2b', 'inv', ['inum', 'idt']))->groupBy('row.gstin') as $ctin => $list) {
            $data['b2b'][] = ['ctin' => (string) $ctin, 'inv' => $list->map(fn (array $b): array => $b['inv'] + [
                'pos' => $b['row']['pos'], 'rchrg' => $b['row']['reverse_charge'] ? 'Y' : 'N', 'inv_typ' => 'R', 'itms' => $b['itms'],
            ])->values()->all()];
        }
        foreach (collect($bills('cdnr', 'nt', ['nt_num', 'nt_dt']))->groupBy('row.gstin') as $ctin => $list) {
            $data['cdnr'][] = ['ctin' => (string) $ctin, 'nt' => $list->map(fn (array $b): array => ['ntty' => 'C'] + $b['nt'] + [
                'pos' => $b['row']['pos'], 'rchrg' => $b['row']['reverse_charge'] ? 'Y' : 'N', 'inv_typ' => 'R', 'itms' => $b['itms'],
            ])->values()->all()];
        }
        if ($this->period->type === 'iff') {
            return PortalJson::encode($data);
        }

        foreach (collect($bills('b2cl', 'inv', ['inum', 'idt']))->groupBy('row.pos') as $pos => $list) {
            $data['b2cl'][] = ['pos' => str_pad((string) $pos, 2, '0', STR_PAD_LEFT), 'inv' => $list->map(fn (array $b): array => $b['inv'] + ['itms' => $b['itms']])->values()->all()];
        }
        foreach ($bills('cdnur', 'nt', ['nt_num', 'nt_dt']) as $b) {
            $data['cdnur'][] = ['typ' => 'B2CL', 'ntty' => 'C'] + $b['nt'] + ['pos' => $b['row']['pos'], 'itms' => $b['itms']];
        }
        foreach ($this->tables['b2cs'] as $r) {
            $data['b2cs'][] = ['sply_ty' => $r['supply'] === 'Inter-state' ? 'INTER' : 'INTRA', 'pos' => $r['pos'], 'typ' => 'OE', 'rt' => $n($r['rate']), 'txval' => $n($r['taxable'])] + $tax($r);
        }
        foreach ($this->tables['nil'] as $r) {
            $data['nil']['inv'][] = ['sply_ty' => $r['code'], 'expt_amt' => 0, 'nil_amt' => $n($r['taxable']), 'ngsup_amt' => 0];
        }
        foreach (['hsn_b2b', 'hsn_b2c'] as $bucket) {
            foreach ($this->tables[$bucket] as $i => $r) {
                $data['hsn'][$bucket][] = ['num' => $i + 1, 'hsn_sc' => $r['hsn'], 'desc' => '', 'user_desc' => '', 'uqc' => $r['uqc'], 'qty' => $n($r['qty']), 'rt' => $n($r['rate']), 'txval' => $n($r['taxable']),
                    'iamt' => $n($r['igst']), 'camt' => $n($r['cgst']), 'samt' => $n($r['sgst']), 'csamt' => 0];
            }
        }
        foreach (collect($this->tables['docs'])->groupBy('code') as $code => $list) {
            $data['doc_issue']['doc_det'][] = ['doc_num' => (int) $code, 'docs' => $list->values()->map(fn (array $r, int $i): array => [
                'num' => $i + 1, 'from' => $r['from'], 'to' => $r['to'], 'totnum' => $r['total'], 'cancel' => $r['cancelled'], 'net_issue' => $r['net'],
            ])->all()];
        }

        return PortalJson::encode($data);
    }

    /** IGST on an inter-state line, else CGST and SGST. @param array<string, mixed> $r @return array<string, mixed> */
    private function taxOf(array $r): array
    {
        $n = PortalJson::num(...);
        $tax = Money::of($r['igst'])->isZero() ? ['camt' => $n($r['cgst']), 'samt' => $n($r['sgst'])] : ['iamt' => $n($r['igst'])];

        return $tax + ['csamt' => 0];
    }
}
