<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Actions\Masters\LedgerActions;
use App\Actions\Masters\ProductActions;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\LineInput;
use App\Domain\Gst\Returns\GstStates;
use App\Enums\PartyType;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\State;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherSeries;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A month of sales less sales returns of an online marketplace (module 30, Akash 25 Dec): all orders are added up
 * state-wise per HSN and GST rate, and each state becomes one sales bill of the party "Online Selling Through ..." with
 * products "Product HSN 6109@5%". It is B2C small in GSTR-1. Where more came back than was sold, the difference is a
 * credit note. Nothing is saved until every row is understood, so a month is never half in the books.
 *
 * Each marketplace only says how its files are read.
 *
 * @phpstan-type SalesRow array{kind: 'sales'|'returns', row: int, state: string, hsn: string, rate: string, gstin: string, month: ?string, qty: BigDecimal, taxable: BigDecimal, total: BigDecimal}
 */
abstract class OnlineSalesImporter
{
    /** Type of the import and `sales_channel` of its bills. */
    public const TYPE = '';

    /** Name of the marketplace, also of the number series, so the company's own bill numbers have no gaps. */
    public const NAME = '';

    public const PARTY = '';

    /** Prefix of the bill numbers; credit notes get an R after it. */
    protected const PREFIX = '';

    /** Spellings that differ from our state list (lower case letters only, "and" left out). */
    private const STATE_ALIASES = [
        'orissa' => '21', 'keralam' => '32', 'pondicherry' => '34', 'uttaranchal' => '05', 'chattisgarh' => '22', 'chhatisgarh' => '22', 'telengana' => '36',
        'newdelhi' => '07', 'nctofdelhi' => '07', 'delhincr' => '07', 'tamilnad' => '33', 'andamannicobar' => '35', 'andamannicobarisland' => '35',
        'dadranagarhaveli' => '26', 'damandiu' => '26', 'dadranagarhavelidamandiu' => '26', 'jammukashmir' => '01', 'lakshadweepislands' => '31',
    ];

    final public function __construct(
        private readonly VoucherService $vouchers,
        private readonly LedgerActions $ledgers,
        private readonly ProductActions $products,
        private readonly GstCalculator $gst,
    ) {}

    /**
     * The rows of the uploaded files. Rows of kind "returns" are plain amounts that are taken off the sales.
     *
     * @param  list<string>  $problems  what stops the import
     * @param  list<string>  $notes  what the user should know
     * @return list<array{label: string, rows: list<SalesRow>}>
     */
    abstract protected function files(Import $import, array &$problems, array &$notes): array;

    /** @param string $month "2026-11" */
    public function start(string $path, string $month, bool $reduceStock, ?User $user, bool $hasReturns = false): Import
    {
        return Import::query()->create([
            'user_id' => $user?->id, 'type' => static::TYPE, 'file_path' => $path, 'mode' => 'all_or_nothing', 'status' => 'pending',
            'summary' => ['month' => $month, 'has_returns' => $hasReturns, 'reduce_stock' => $reduceStock],
        ]);
    }

    public function validate(Import $import): Import
    {
        $plan = $this->plan($import, self::company($import));
        $docs = collect($plan['docs']);
        $import->forceFill([
            'status' => 'validated',
            'summary' => array_merge($import->summary ?? [], [
                'total' => $docs->count(),
                'valid' => $plan['problems'] === [] ? $docs->where('existing', false)->count() : 0,
                'invalid' => count($plan['problems']),
                'existing' => $docs->where('existing', true)->count(),
                'party' => static::PARTY,
                'new_party' => $plan['new_party'],
                'new_products' => $plan['new_products'],
                'totals' => $plan['totals'],
                'notes' => $plan['notes'],
                'preview' => $docs->map(self::previewRow(...))->all(),
            ]),
            'errors' => array_map(fn (string $m): array => ['row' => 0, 'column' => '', 'message' => $m], $plan['problems']),
        ])->save();

        return $import;
    }

    public function commit(Import $import, ?User $user): Import
    {
        return DB::transaction(function () use ($import, $user): Import {
            // A second press of the button, or the same month in another window, waits here.
            $company = Company::query()->lockForUpdate()->findOrFail($import->company_id);
            $import->refresh();
            if ($import->status === 'committed') {
                throw new DomainException('This import was already committed.', 'IMPORT_ALREADY_COMMITTED');
            }
            $plan = $this->plan($import, $company);
            if ($plan['problems'] !== []) {
                throw new DomainException('Nothing was imported. '.$plan['problems'][0], 'IMPORT_HAS_ERRORS', ['file' => $plan['problems']]);
            }

            $created = 0;
            $partyId = $plan['party_id'];
            foreach ($plan['docs'] as $doc) {
                if ($doc['existing']) {
                    continue;
                }
                $partyId ??= $this->ledgers->save(['name' => static::PARTY, 'state_id' => $company->state_id], null, PartyType::Customer)->id;
                $this->write($company, $doc, $partyId, $plan['date'], (bool) ($import->summary['reduce_stock'] ?? false), $user);
                $created++;
            }
            $import->forceFill([
                'status' => 'committed',
                'summary' => array_merge($import->summary ?? [], ['created' => $created, 'updated' => 0, 'skipped' => count($plan['docs']) - $created]),
            ])->save();

            return $import;
        });
    }

    /**
     * Reads the files and works out the bills, without saving anything.
     *
     * @return array{date: string, docs: list<array<string, mixed>>, problems: list<string>, notes: list<string>, party_id: ?int, new_party: bool, new_products: list<string>, totals: array<string, string>}
     */
    private function plan(Import $import, Company $company): array
    {
        $summary = $import->summary ?? [];
        $month = CarbonImmutable::createFromFormat('!Y-m', (string) $summary['month']) ?: throw new DomainException('Choose the month.', 'VALIDATION_FAILED');
        if (! $company->isGstRegistered() || ! $company->gstin) {
            throw new DomainException('Add the GSTIN of the company first (Company settings).', 'COMPANY_WITHOUT_GSTIN');
        }
        if ($month->endOfMonth()->isFuture()) {
            throw new DomainException($month->format('F Y').' is not over yet. Import a month after it ends, so every order is in the file.', 'VALIDATION_FAILED', ['month' => ['Choose a month that is over.']]);
        }
        $date = $month->endOfMonth()->toDateString();
        $this->vouchers->financialYearFor($company, $date); // open year and month

        $problems = $notes = [];
        $files = $this->files($import, $problems, $notes);
        $states = $lines = $unknown = $badRates = $rateOk = [];
        foreach ($files as ['label' => $label, 'rows' => $rows]) {
            $otherGstin = $otherMonths = $lateReturns = [];
            foreach ($rows as $r) {
                $kind = $r['kind'];
                if ($r['gstin'] !== '' && $r['gstin'] !== strtoupper($company->gstin)) {
                    $otherGstin[$r['gstin']] = ($otherGstin[$r['gstin']] ?? 0) + 1;

                    continue;
                }
                // Meesho gives only the number of the month, and for a return it may be the month of the sale.
                $full = str_contains((string) $r['month'], '-');
                if ($r['month'] !== null && ($full ? $r['month'] !== $month->format('Y-m') : (int) $r['month'] !== $month->month)) {
                    $name = $full ? CarbonImmutable::parse($r['month'].'-01')->format('F Y') : (CarbonImmutable::create(2026, (int) $r['month'], 1)?->format('F') ?? $r['month']);
                    $kind === 'sales' || $full ? $otherMonths[$name] = ($otherMonths[$name] ?? 0) + 1 : $lateReturns[$name] = ($lateReturns[$name] ?? 0) + 1;
                }
                $state = $states[$r['state']] ??= self::state($r['state']) ?? false;
                if ($state === false) {
                    $unknown[$r['state']] ??= "{$label}, row {$r['row']}: state \"{$r['state']}\" is not known.";

                    continue;
                }
                if (! ($rateOk[$r['rate']] ??= VoucherService::isAllowedRate($r['rate']))) {
                    $badRates[$r['rate']] ??= "{$label}, row {$r['row']}: GST {$r['rate']}% is not in your GST tax masters. Add it there first.";

                    continue;
                }
                $key = $r['hsn'].'|'.$r['rate'];
                $line = $lines[$state->gst_code][$key] ?? ['hsn' => $r['hsn'], 'rate' => $r['rate']]
                    + array_fill_keys(['sales_qty', 'sales_taxable', 'sales_total', 'returns_qty', 'returns_taxable', 'returns_total'], BigDecimal::zero());
                foreach (['qty', 'taxable', 'total'] as $k) {
                    $line["{$kind}_{$k}"] = $line["{$kind}_{$k}"]->plus($r[$k]);
                }
                $lines[$state->gst_code][$key] = $line;
            }
            foreach ($otherGstin as $gstin => $count) {
                $text = "{$label}: {$count} ".($count === 1 ? 'row is' : 'rows are')." of GSTIN {$gstin}, not of this company ({$company->gstin}).";
                // A seller with two GSTINs may get both in one file; a file without any row of ours is the wrong file.
                $count === count($rows) ? $problems[] = $text : $notes[] = $text.' Left out.';
            }
            $marked = fn (array $months): string => "{$label}: ".array_sum($months).' '.(array_sum($months) === 1 ? 'row is' : 'rows are').' of '.implode(', ', array_keys($months)).", but you chose {$month->format('F Y')}.";
            if ($otherMonths !== []) {
                $problems[] = $marked($otherMonths).' Choose the month of the file.';
            }
            if ($lateReturns !== []) {
                $notes[] = $marked($lateReturns).' They are still taken off this month\'s sales.';
            }
        }
        $problems = array_merge($problems, array_values($unknown), array_values($badRates));

        $party = Ledger::query()->with('group')->where('name', static::PARTY)->first();
        if ($party !== null && $party->party_type !== PartyType::Customer && $party->group?->system_key !== 'sundry_debtors') {
            $problems[] = 'The ledger "'.static::PARTY.'" is under '.($party->group->name ?? 'another group').'. Move it to Sundry Debtors first.';
        }
        if ($lines === [] && $problems === []) {
            $problems[] = 'There are no sales or returns in the files.';
        }

        ksort($lines);
        $docs = [];
        foreach ($lines as $code => $stateLines) {
            ksort($stateLines);
            $sold = array_filter($stateLines, fn (array $l): bool => $l['sales_taxable']->isGreaterThan($l['returns_taxable']));
            $back = array_filter($stateLines, fn (array $l): bool => $l['sales_taxable']->isLessThan($l['returns_taxable']));
            foreach ([[VoucherType::Sales, $sold], [VoucherType::CreditNote, $back]] as [$type, $some]) {
                if ($some !== []) {
                    $docs[] = $this->document($company, $type, (string) $code, array_values($some), $month, $notes);
                }
            }
        }

        $newProducts = $sums = [];
        foreach (['sales', 'returns'] as $kind) {
            foreach (['qty', 'taxable', 'total'] as $k) {
                $sums["{$kind}_{$k}"] = Money::sum(array_map(fn (array $l): BigDecimal => $l["{$kind}_{$k}"], array_merge(...array_map(array_values(...), array_values($lines)))));
            }
        }
        $net = fn (string $k): BigDecimal => Money::sum(array_map(fn (array $d): BigDecimal => $d['type'] === VoucherType::Sales ? Money::of($d[$k]) : Money::of($d[$k])->negated(), $docs));
        $names = array_unique(array_merge(...array_map(fn (array $d): array => array_column($d['lines'], 'product'), $docs)));
        $have = Product::query()->whereIn('name', $names)->pluck('name')->map(fn (string $n): string => mb_strtolower($n))->all();
        foreach ($names as $name) {
            if (! in_array(mb_strtolower($name), $have, true)) {
                $newProducts[] = $name;
            }
        }
        $totals = [
            'sales_qty' => self::qty($sums['sales_qty']), 'sales_taxable' => Money::str($sums['sales_taxable']), 'sales_total' => Money::str($sums['sales_total']),
            'returns_qty' => self::qty($sums['returns_qty']), 'returns_taxable' => Money::str($sums['returns_taxable']), 'returns_total' => Money::str($sums['returns_total']),
            'net_taxable' => Money::str($net('taxable')), 'net_cgst' => Money::str($net('cgst')), 'net_sgst' => Money::str($net('sgst')), 'net_igst' => Money::str($net('igst')),
            'net_total' => Money::str($net('total')), 'file_total' => Money::str($sums['sales_total']->minus($sums['returns_total'])),
        ];

        return ['date' => $date, 'docs' => $docs, 'problems' => $problems, 'notes' => array_values(array_unique($notes)), 'party_id' => $party?->id, 'new_party' => $party === null, 'new_products' => $newProducts, 'totals' => $totals];
    }

    /**
     * One sales bill, or the credit note of what came back above the sales.
     *
     * @param  non-empty-list<array<string, mixed>>  $lines
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private function document(Company $company, VoucherType $type, string $stateCode, array $lines, CarbonImmutable $month, array &$notes): array
    {
        $state = State::query()->where('gst_code', $stateCode)->firstOrFail();
        $interstate = $state->id !== (int) $company->state_id;
        $out = $results = [];
        $fileTotal = BigDecimal::zero();
        foreach ($lines as $l) {
            $sign = $type === VoucherType::Sales ? 1 : -1;
            $diff = fn (string $k): BigDecimal => $l["sales_{$k}"]->minus($l["returns_{$k}"])->multipliedBy($sign);
            $name = 'Product HSN '.$l['hsn'].'@'.$l['rate'].'%';
            $qty = $diff('qty');
            if (! $qty->isPositive()) {
                $notes[] = "{$state->name}, {$name}: the amounts leave ".Money::format($diff('taxable')).' but the quantities leave nothing, so the quantity is taken as 1.';
                $qty = BigDecimal::one();
            }
            $hsn = preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', $l['hsn']) === 1 ? $l['hsn'] : null;
            if ($hsn === null) {
                $notes[] = "HSN \"{$l['hsn']}\" is not 4, 6 or 8 digits. Correct it on the product \"{$name}\" and on the bill before filing GST.";
            }
            $taxable = Money::round2($diff('taxable'));
            if ($taxable->isZero()) {
                continue; // less than a paisa
            }
            $results[] = $r = $this->gst->line(new LineInput('1', (string) $taxable, '0', $l['rate']), $interstate);
            $fileTotal = $fileTotal->plus($diff('total'));
            $out[] = [
                'product' => $name, 'hsn' => $hsn, 'gst_rate' => $l['rate'], 'qty' => (string) Money::round3($qty), 'taxable' => (string) $taxable,
                'rate' => (string) $taxable->dividedBy($qty, 4, RoundingMode::HalfUp), 'total' => (string) $r->total,
                'sales_qty' => self::qty($l['sales_qty']), 'returns_qty' => self::qty($l['returns_qty']),
                'sales_taxable' => Money::str($l['sales_taxable']), 'returns_taxable' => Money::str($l['returns_taxable']),
            ];
        }
        $t = $this->gst->totals($results, false);
        // GST worked out on the merged amount can differ by paise from the GST of the single orders: kept as round-off.
        $gap = Money::round2($fileTotal)->minus($t->beforeRound);
        $roundOff = $gap->abs()->isLessThan(1) ? $gap : BigDecimal::zero()->toScale(2);
        if (! $gap->isEqualTo($roundOff)) {
            $notes[] = "{$state->name}: the files come to ".Money::format($fileTotal).', the GST rate on the taxable value gives '.Money::format($t->beforeRound).'. The bill uses the taxable value and the GST rate.';
        }
        $existing = Voucher::query()->where('sales_channel', static::TYPE)->where('status', VoucherStatus::Posted->value)->ofType($type)
            ->where('place_of_supply_state_id', $state->id)
            ->whereBetween('date', [$month->toDateString(), $month->endOfMonth()->toDateString()])->value('voucher_number');

        return [
            'type' => $type, 'state_id' => $state->id, 'state' => GstStates::label($stateCode), 'lines' => $out, 'month' => $month->format('F Y'),
            'taxable' => (string) $t->taxable, 'cgst' => (string) $t->cgst, 'sgst' => (string) $t->sgst, 'igst' => (string) $t->igst,
            'round_off' => (string) $roundOff, 'total' => (string) $t->beforeRound->plus($roundOff),
            'existing' => $existing !== null, 'number' => $existing,
        ];
    }

    /**
     * @param  array<string, mixed>  $doc
     */
    private function write(Company $company, array $doc, int $partyId, string $date, bool $reduceStock, ?User $user): void
    {
        $items = [];
        foreach ($doc['lines'] as $l) {
            $productId = Product::query()->where('name', $l['product'])->value('id') ?? $this->products->save([
                'name' => $l['product'], 'unit_id' => Unit::query()->where('code', 'NOS')->firstOrFail()->id, 'hsn_sac' => $l['hsn'],
                'gst_rate' => (string) Money::round2($l['gst_rate']), 'type' => Product::TYPE_GOODS, 'sales_rate' => '0',
            ])->id;
            $items[] = ['product_id' => $productId, 'qty' => $l['qty'], 'rate' => $l['rate'], 'gst_rate' => $l['gst_rate'], 'hsn_sac' => $l['hsn']];
        }
        $isNote = $doc['type'] === VoucherType::CreditNote;
        $in = VoucherInput::fromArray($doc['type'], [
            'date' => $date, 'party_ledger_id' => $partyId, 'place_of_supply_state_id' => $doc['state_id'], 'series_id' => $this->series($company, $doc['type'], $date)->id,
            'items' => $items, 'note_type' => $isNote ? 'item' : null, 'reason' => $isNote ? static::NAME.' returns more than sales' : null,
            'narration' => static::NAME." {$doc['month']}, {$doc['state']}: ".($isNote ? 'returns above the sales of the month' : 'sales less returns').' (B2C small)',
        ]);
        $given = get_object_vars($in);
        $given['items'] = array_map(fn (int $n): object => new ($in->items[$n]::class)(...[...get_object_vars($in->items[$n]), 'taxable' => $doc['lines'][$n]['taxable']]), array_keys($in->items));
        $this->vouchers->create($company, new VoucherInput(...[...$given, 'roundOff' => $doc['round_off'], 'salesChannel' => static::TYPE, 'movesStock' => $reduceStock]), $user);
    }

    private function series(Company $company, VoucherType $type, string $date): VoucherSeries
    {
        $fy = $this->vouchers->financialYearFor($company, $date);

        return VoucherSeries::query()->firstOrCreate(
            ['financial_year_id' => $fy->id, 'voucher_type' => $type->value, 'name' => static::NAME],
            // At most 16 characters with the number (GST rule 46).
            ['prefix' => static::PREFIX.($type === VoucherType::Sales ? '/' : 'R/').substr($fy->label, 2).'/', 'suffix' => '', 'next_number' => 1, 'padding' => 4, 'is_default' => false],
        );
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private static function previewRow(array $d): array
    {
        return [
            'type' => $d['type']->value, 'type_label' => $d['type'] === VoucherType::Sales ? 'Sales bill' : 'Credit note', 'state' => $d['state'],
            'existing' => $d['existing'], 'number' => $d['number'], 'status' => $d['existing'] ? 'Already in your books ('.$d['number'].')' : 'Ready',
            'lines' => array_map(fn (array $l): array => ['qty' => self::qty(Money::of($l['qty']))] + array_diff_key($l, ['rate' => 1, 'hsn' => 1]), $d['lines']),
        ] + array_intersect_key($d, ['taxable' => 1, 'cgst' => 1, 'sgst' => 1, 'igst' => 1, 'round_off' => 1, 'total' => 1]);
    }

    private static function state(string $name): ?State
    {
        $key = fn (string $s): string => str_replace(['and', '&'], '', (string) preg_replace('/[^a-z&]/', '', mb_strtolower($s)));
        $wanted = $key($name);
        if ($wanted === '') {
            return null;
        }
        $code = self::STATE_ALIASES[$wanted] ?? null;

        return State::query()->get()->first(fn (State $s): bool => $code !== null ? $s->gst_code === $code : $key($s->name) === $wanted);
    }

    private static function qty(BigDecimal $q): string
    {
        return (string) Money::round3($q)->strippedOfTrailingZeros();
    }

    private static function company(Import $import): Company
    {
        return Company::query()->findOrFail($import->company_id);
    }
}
