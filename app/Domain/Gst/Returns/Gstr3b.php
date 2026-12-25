<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\BigDecimal;

/**
 * GSTR-3B of a company for a period from its own books (module 27): output tax, input tax credit and what is left to pay.
 * GST that can't be claimed (an expense saved with "ITC" off) is shown in 4(A)(5) and taken out again in 4(B)(1),
 * the way the portal fills it from GSTR-2B.
 */
final class Gstr3b
{
    private const TAXES = ['igst', 'cgst', 'sgst'];

    /** @var array<string, array{taxable: BigDecimal, igst: BigDecimal, cgst: BigDecimal, sgst: BigDecimal}> */
    private array $box = [];

    /** @var array<string, array{taxable: BigDecimal, igst: BigDecimal}> place of supply => inter-state sales to unregistered buyers */
    private array $unregistered = [];

    /** @var array<string, array{credit: array<string, BigDecimal>, cash: BigDecimal}> */
    private array $payment = [];

    public function __construct(private readonly Company $company, private readonly ReturnPeriod $period)
    {
        if (! $company->gstin) {
            throw new DomainException('Add the GSTIN of the company first (Company settings). A GST return needs it.', 'COMPANY_WITHOUT_GSTIN');
        }
        foreach (['outward', 'nil', 'inward_rc', 'itc_rc', 'itc_other', 'itc_blocked', 'exempt_inter', 'exempt_intra'] as $k) {
            $this->box[$k] = ['taxable' => Money::zero(), 'igst' => Money::zero(), 'cgst' => Money::zero(), 'sgst' => Money::zero()];
        }
        $this->build();
        $this->setOff();
    }

    private function build(): void
    {
        $notes = [VoucherType::CreditNote, VoucherType::DebitNote];
        $vouchers = Voucher::query()->with(['items', 'placeOfSupply', 'party'])->where('status', VoucherStatus::Posted->value)
            ->whereIn('voucher_type', [VoucherType::Sales->value, VoucherType::CreditNote->value, VoucherType::DebitNote->value, ...VoucherType::inputTaxValues()])
            ->whereBetween('date', [$this->period->from->toDateString(), $this->period->to->toDateString()])->orderBy('id')->get();
        foreach ($vouchers as $v) {
            $sign = in_array($v->voucher_type, $notes, true) ? -1 : 1;
            $sale = $v->voucher_type->isSalesSide();
            foreach (Gstr1::byRate($v->items) as $rate => $sum) {
                $zero = Money::of((string) $rate)->isZero();
                if ($sale) {
                    $this->add($zero ? 'nil' : 'outward', $sum, $sign);
                    if (! $zero && $v->is_interstate && Gstr1::gstin($v) === null) {
                        $pos = $v->placeOfSupply->gst_code ?? substr((string) $this->company->gstin, 0, 2);
                        $this->unregistered[$pos] ??= ['taxable' => Money::zero(), 'igst' => Money::zero()];
                        foreach (['taxable', 'igst'] as $k) {
                            $this->unregistered[$pos][$k] = $this->unregistered[$pos][$k]->plus($sum[$k]->multipliedBy($sign));
                        }
                    }

                    continue;
                }
                if ($zero) {
                    $this->add($v->is_interstate ? 'exempt_inter' : 'exempt_intra', $sum, $sign);

                    continue;
                }
                if ($v->reverse_charge) {
                    $this->add('inward_rc', $sum, $sign);
                }
                $this->add($v->reverse_charge ? 'itc_rc' : 'itc_other', $sum, $sign);
                if (! $v->itc_eligible) {
                    $this->add('itc_blocked', $sum, $sign);
                }
            }
        }
        ksort($this->unregistered);
    }

    /** @param array{taxable: BigDecimal, igst: BigDecimal, cgst: BigDecimal, sgst: BigDecimal} $sum */
    private function add(string $box, array $sum, int $sign): void
    {
        foreach ($sum as $k => $amount) {
            $this->box[$box][$k] = $this->box[$box][$k]->plus($amount->multipliedBy($sign));
        }
    }

    /** @return array{igst: BigDecimal, cgst: BigDecimal, sgst: BigDecimal} 4(C) */
    private function netCredit(): array
    {
        $out = [];
        foreach (self::TAXES as $t) {
            $out[$t] = $this->box['itc_rc'][$t]->plus($this->box['itc_other'][$t])->minus($this->box['itc_blocked'][$t]);
        }

        return $out;
    }

    /**
     * Uses the credit of this period in the order of the law (rule 88A): IGST credit first, on IGST and then on
     * CGST/SGST; then CGST and SGST credit on their own tax and what is left of it on IGST. Reverse charge is paid in cash.
     */
    private function setOff(): void
    {
        $due = $credit = [];
        foreach (self::TAXES as $t) {
            $due[$t] = self::positive($this->box['outward'][$t]);
            $credit[$t] = self::positive($this->netCredit()[$t]);
            $this->payment[$t] = ['credit' => ['igst' => Money::zero(), 'cgst' => Money::zero(), 'sgst' => Money::zero()], 'cash' => Money::zero()];
        }
        $use = function (string $from, string $on, ?BigDecimal $upTo = null) use (&$due, &$credit): void {
            $amount = BigDecimal::min($credit[$from], $due[$on], ...($upTo ? [$upTo] : []));
            $credit[$from] = $credit[$from]->minus($amount);
            $due[$on] = $due[$on]->minus($amount);
            $this->payment[$on]['credit'][$from] = $this->payment[$on]['credit'][$from]->plus($amount);
        };
        $use('igst', 'igst');
        foreach (['cgst', 'sgst'] as $t) {
            $use('igst', $t, self::positive($due[$t]->minus($credit[$t]))); // first where the own credit is not enough
        }
        foreach (['cgst', 'sgst'] as $t) {
            $use('igst', $t);
        }
        foreach (['cgst', 'sgst'] as $t) {
            $use($t, $t);
            $use($t, 'igst');
        }
        foreach (self::TAXES as $t) {
            $this->payment[$t]['cash'] = $due[$t]->plus(self::positive($this->box['inward_rc'][$t]));
        }
    }

    private static function positive(BigDecimal $v): BigDecimal
    {
        return $v->isNegative() ? Money::zero() : $v;
    }

    /** The return as printed: headings and lines. @return list<array<string, mixed>> */
    public function rows(): array
    {
        $b = $this->box;
        $line = fn (string $no, string $name, array $v): array => ['table' => $no, 'name' => $name]
            + array_map(fn ($a): ?string => $a === null ? null : Money::str($a), ['taxable' => $v['taxable'] ?? null, 'igst' => $v['igst'] ?? null, 'cgst' => $v['cgst'] ?? null, 'sgst' => $v['sgst'] ?? null]);
        $head = fn (string $no, string $name): array => ['table' => $no, 'name' => $name, 'kind' => 'group', 'taxable' => null, 'igst' => null, 'cgst' => null, 'sgst' => null];
        $credit = fn (array $v): array => array_diff_key($v, ['taxable' => 1]);
        $zero = ['taxable' => '0', 'igst' => '0', 'cgst' => '0', 'sgst' => '0'];
        $all = [];
        foreach (self::TAXES as $t) {
            $all[$t] = $b['itc_rc'][$t]->plus($b['itc_other'][$t]);
        }

        $rows = [
            $head('3.1', 'Outward supplies and reverse charge'),
            $line('3.1(a)', 'Taxable sales (other than zero rated, nil rated and exempt)', $b['outward']),
            $line('3.1(b)', 'Zero rated sales (exports)', $zero),
            $line('3.1(c)', 'Nil rated and exempt sales', ['taxable' => $b['nil']['taxable']]),
            $line('3.1(d)', 'Purchases on reverse charge', $b['inward_rc']),
            $line('3.1(e)', 'Non-GST sales', ['taxable' => '0']),
            $head('3.2', 'Of 3.1(a), inter-state sales to unregistered buyers'),
        ];
        foreach ($this->unregistered as $pos => $v) {
            $rows[] = $line('3.2', 'Place of supply '.GstStates::label((string) $pos), $v);
        }
        if ($this->unregistered === []) {
            $rows[] = $line('3.2', 'None', ['taxable' => '0', 'igst' => '0']);
        }

        return [
            ...$rows,
            $head('4', 'Input tax credit (ITC)'),
            $line('4(A)(3)', 'Reverse charge', $credit($b['itc_rc'])),
            $line('4(A)(5)', 'All other ITC', $credit($b['itc_other'])),
            $line('4(B)(1)', 'Taken back: ITC that can not be claimed', $credit($b['itc_blocked'])),
            ['kind' => 'group'] + $line('4(C)', 'Net ITC', $this->netCredit()),
            $head('5', 'Exempt, nil rated and non-GST purchases'),
            $line('5', 'Inter-state', ['taxable' => $b['exempt_inter']['taxable']]),
            $line('5', 'Intra-state', ['taxable' => $b['exempt_intra']['taxable']]),
            $head('6.1', 'Payment of tax (earlier credit balance on the portal not counted)'),
            $line('6.1', 'Tax to pay', array_combine(self::TAXES, array_map(fn (string $t): BigDecimal => self::positive($b['outward'][$t])->plus(self::positive($b['inward_rc'][$t])), self::TAXES))),
            $line('6.1', 'Paid with IGST credit', array_map(fn (array $p): BigDecimal => $p['credit']['igst'], $this->payment)),
            $line('6.1', 'Paid with CGST credit', array_map(fn (array $p): BigDecimal => $p['credit']['cgst'], $this->payment)),
            $line('6.1', 'Paid with SGST credit', array_map(fn (array $p): BigDecimal => $p['credit']['sgst'], $this->payment)),
            ['kind' => 'group'] + $line('6.1', 'To pay in cash', array_map(fn (array $p): BigDecimal => $p['cash'], $this->payment)),
        ];
    }

    /** @return array<string, string> */
    public function totals(): array
    {
        $sum = fn (array $v): string => Money::str(Money::sum(array_map(fn (string $t) => $v[$t], self::TAXES)));

        return [
            'output_tax' => $sum($this->box['outward']), 'net_itc' => $sum($this->netCredit()),
            'cash_to_pay' => $sum(array_map(fn (array $p): BigDecimal => $p['cash'], $this->payment)),
        ];
    }

    public function fileName(): string
    {
        return 'GSTR3B_'.$this->company->gstin.'_'.$this->period->portal().'.json';
    }

    /** The file as the portal's GSTR-3B offline utility writes it. */
    public function json(): string
    {
        $n = PortalJson::num(...);
        $tax = fn (array $v): array => ['iamt' => $n($v['igst']), 'camt' => $n($v['cgst']), 'samt' => $n($v['sgst']), 'csamt' => 0];
        $none = ['iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
        $b = $this->box;

        return PortalJson::encode([
            'gstin' => $this->company->gstin,
            'ret_period' => $this->period->portal(),
            'sup_details' => [
                'osup_det' => ['txval' => $n($b['outward']['taxable'])] + $tax($b['outward']),
                'osup_zero' => ['txval' => 0, 'iamt' => 0, 'csamt' => 0],
                'osup_nil_exmp' => ['txval' => $n($b['nil']['taxable'])],
                'isup_rev' => ['txval' => $n($b['inward_rc']['taxable'])] + $tax($b['inward_rc']),
                'osup_nongst' => ['txval' => 0],
            ],
            'inter_sup' => [
                'unreg_details' => array_map(fn ($pos, array $v): array => ['pos' => str_pad((string) $pos, 2, '0', STR_PAD_LEFT), 'txval' => $n($v['taxable']), 'iamt' => $n($v['igst'])], array_keys($this->unregistered), $this->unregistered),
                'comp_details' => [], 'uin_details' => [],
            ],
            'itc_elg' => [
                'itc_avl' => [
                    ['ty' => 'IMPG'] + $none, ['ty' => 'IMPS'] + $none, ['ty' => 'ISRC'] + $tax($b['itc_rc']),
                    ['ty' => 'ISD'] + $none, ['ty' => 'OTH'] + $tax($b['itc_other']),
                ],
                'itc_rev' => [['ty' => 'RUL'] + $tax($b['itc_blocked']), ['ty' => 'OTH'] + $none],
                'itc_net' => $tax($this->netCredit()),
                'itc_inelg' => [['ty' => 'RUL'] + $none, ['ty' => 'OTH'] + $none],
            ],
            'inward_sup' => ['isup_details' => [
                ['ty' => 'GST', 'inter' => $n($b['exempt_inter']['taxable']), 'intra' => $n($b['exempt_intra']['taxable'])],
                ['ty' => 'NONGST', 'inter' => 0, 'intra' => 0],
            ]],
            'intr_ltfee' => ['intr_details' => $none],
        ]);
    }
}
