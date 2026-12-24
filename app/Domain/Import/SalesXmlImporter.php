<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Actions\Masters\LedgerActions;
use App\Actions\Masters\ProductActions;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherNumberService;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\GstinValidator;
use App\Domain\Gst\LineInput;
use App\Enums\PartyType;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\State;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Sales bills from an XML export of another accounting program (module 21, T-217, Akash 24 Dec).
 * Same two steps as the Excel import: validate() stores a preview of every bill (new or existing
 * client, new products, totals in the file and here, problems), commit() saves the good ones through
 * VoucherService, keeping each bill's own number. Bills whose number is already in the books are
 * skipped, never changed.
 */
final class SalesXmlImporter
{
    public const TYPE = 'sales_xml';

    public const MAX_BILLS = 2000;

    /** Totals that differ by more than this are shown as a warning (round-off is at most 0.50). */
    private const TOTAL_TOLERANCE = '1.00';

    public function __construct(
        private readonly VoucherService $vouchers,
        private readonly LedgerActions $ledgers,
        private readonly ProductActions $products,
        private readonly GstCalculator $gst,
    ) {}

    public function validate(Import $import): Import
    {
        $company = self::company($import);
        [$bills, $errors] = $this->parse($import, $company);
        $newClients = $newProducts = [];
        foreach ($bills as $b) {
            if ($b['existing']) {
                continue;
            }
            if ($b['party_status'] === 'new') {
                $newClients[$b['party']] = true;
            }
            foreach ($b['new_products'] as $p) {
                $newProducts[$p] = true;
            }
        }

        $import->forceFill([
            'status' => 'validated',
            'summary' => array_merge($import->summary ?? [], [
                'total' => count($bills),
                'valid' => count(array_filter($bills, fn ($b) => $b['ok'])),
                'invalid' => count(array_filter($bills, fn ($b) => ! $b['ok'] && ! $b['existing'])),
                'existing' => count(array_filter($bills, fn ($b) => $b['existing'])),
                'new_clients' => array_keys($newClients),
                'new_products' => array_keys($newProducts),
                'preview' => array_map(fn ($b) => self::previewRow($b), array_slice($bills, 0, 500)),
            ]),
            'errors' => $errors,
        ])->save();

        return $import;
    }

    /** Saves every good bill. all_or_nothing: one failure rolls all back. valid_only: skip bad bills. */
    public function commit(Import $import, ?User $user): Import
    {
        if ($import->status === 'committed') {
            throw new DomainException('This import was already committed.', 'IMPORT_ALREADY_COMMITTED');
        }
        $company = self::company($import);
        [$bills, $errors] = $this->parse($import, $company);
        $allOrNothing = $import->mode === 'all_or_nothing';
        $blocking = array_filter($bills, fn ($b) => ! $b['ok'] && ! $b['existing']);
        if ($allOrNothing && $blocking !== []) {
            $import->forceFill(['status' => 'failed', 'errors' => $errors])->save();
            throw new DomainException('Some bills have problems; nothing was imported.', 'IMPORT_HAS_ERRORS', ['file' => [count($blocking).' bill(s) with problems.']]);
        }

        $created = $skipped = 0;
        $existing = count(array_filter($bills, fn ($b) => $b['existing']));
        $run = function () use ($bills, $company, $user, $allOrNothing, &$errors, &$created, &$skipped): void {
            foreach ($bills as $bill) {
                if (! $bill['ok']) {
                    $skipped++;

                    continue;
                }
                try {
                    DB::transaction(fn () => $this->write($company, $bill, $user), attempts: 1);
                    $created++;
                } catch (DomainException $e) {
                    if ($allOrNothing) {
                        throw $e;
                    }
                    $errors[] = ['row' => $bill['row'], 'column' => $bill['number'], 'message' => $e->getMessage()];
                    $skipped++;
                }
            }
        };

        try {
            $allOrNothing ? DB::transaction($run) : $run();
        } catch (DomainException $e) {
            $import->forceFill(['status' => 'failed', 'errors' => array_merge($errors, [['row' => 0, 'column' => '', 'message' => $e->getMessage()]])])->save();
            throw $e;
        }

        $import->forceFill([
            'status' => 'committed',
            'summary' => array_merge($import->summary ?? [], ['created' => $created, 'updated' => 0, 'skipped' => $skipped, 'already_in_books' => $existing]),
            'errors' => $errors,
        ])->save();

        return $import;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array{row:int, column:string, message:string}>}
     */
    private function parse(Import $import, Company $company): array
    {
        $raw = TallyXmlReader::vouchers((string) Storage::disk('local')->get($import->file_path));
        if (count($raw) > self::MAX_BILLS) {
            throw new DomainException('Too many bills in one file (max '.self::MAX_BILLS.'). Export a shorter period.', 'VALIDATION_FAILED', ['file' => ['Too many bills.']]);
        }

        $bills = $errors = [];
        $seen = [];
        $stockUsed = [];
        $allowNegative = (bool) $company->setting('allow_negative_stock');
        foreach ($raw as $v) {
            $bill = $this->prepare($company, $v);

            // Same number twice in the file (same year): only the first one can go in.
            $key = ($bill['fy_id'] ?? 0).'|'.mb_strtolower($bill['number']);
            if (! $bill['existing'] && $bill['number'] !== '' && isset($seen[$key])) {
                $bill['problems']['number'] = 'Same bill number as bill '.$seen[$key].' in this file.';
            }
            $seen[$key] ??= $bill['row'];

            if (! $allowNegative && $bill['problems'] === [] && ! $bill['existing']) {
                $this->checkStock($bill, $stockUsed);
            }

            $bill['ok'] = $bill['problems'] === [] && ! $bill['existing'];
            foreach ($bill['problems'] as $col => $msg) {
                $errors[] = ['row' => $bill['row'], 'column' => $bill['number'] !== '' ? $bill['number'] : (string) $col, 'message' => $msg];
            }
            $bills[] = $bill;
        }

        return [$bills, $errors];
    }

    /** @param array<string, mixed> $v @return array<string, mixed> */
    private function prepare(Company $company, array $v): array
    {
        $problems = $warnings = [];
        $bill = [
            'row' => $v['position'], 'number' => (string) $v['number'], 'date' => $v['date'], 'party' => (string) $v['party'],
            'fy_id' => null, 'existing' => false, 'party_id' => null, 'party_status' => null, 'party_data' => null,
            'lines' => [], 'new_products' => [], 'file_total' => $v['file_total'], 'total_here' => null,
            'narration' => $v['narration'], 'reference' => $v['reference'], 'sales_ledger_id' => null, 'pos_state_id' => null, 'round_off' => null,
            'billing_name' => null, 'billing_address' => null,
        ];

        $type = mb_strtolower((string) $v['type']);
        if (! str_contains($type, 'sale') || str_contains($type, 'return')) {
            $problems['type'] = 'Not a sales bill ('.($v['type'] !== '' ? $v['type'] : 'no voucher type').'), so it is left out.';
        } elseif ($v['cancelled'] || $v['deleted']) {
            $problems['type'] = 'Cancelled or deleted in the file, so it is left out.';
        } elseif ($v['optional']) {
            $problems['type'] = 'Marked optional in the file, so it is left out.';
        }
        if ($bill['number'] === '') {
            $problems['number'] = 'The bill has no number.';
        } elseif (mb_strlen($bill['number']) > 40) {
            $problems['number'] = 'Bill number is longer than 40 characters.';
        }

        if ($bill['date'] === null) {
            $problems['date'] = 'The bill has no date.';
        } else {
            try {
                $fy = $this->vouchers->financialYearFor($company, (string) $bill['date']);
                $bill['fy_id'] = $fy->id;
                if ($bill['number'] !== '' && VoucherNumberService::used($fy, VoucherType::Sales, $bill['number'])) {
                    $bill['existing'] = true;
                }
            } catch (DomainException $e) {
                $problems['date'] = $e->getMessage();
            }
        }

        // Client: same name (spaces and case ignored), else the only client with the same GSTIN, else a new client.
        // A cash bill (party is a cash ledger) stays a cash sale, with the buyer's name printed on it.
        $gstin = GstinValidator::normalize($v['gstin']);
        $byName = $bill['party'] !== '' ? self::byName(Ledger::query(), $bill['party']) : null;
        if ($bill['party'] === '') {
            $problems['party'] = 'The bill has no party.';
        } elseif (self::isCashLedger($bill['party'], $byName)) {
            $bill['party_status'] = 'cash';
            $buyer = $v['buyer'] !== null && mb_strtolower($v['buyer']) !== mb_strtolower($bill['party']) ? $v['buyer'] : null;
            $bill['billing_name'] = $buyer !== null ? mb_substr($buyer, 0, 150) : null;
            $bill['billing_address'] = $v['address'];
            $warnings[] = 'Cash sale'.($buyer !== null ? ' to '.$buyer : '').', kept as a cash sale as in the file.';
        } elseif ($byName !== null) {
            if ($byName->party_type !== PartyType::Customer) {
                $problems['party'] = '"'.$bill['party'].'" is not a client here. Sales bills need a client.';
            } else {
                $bill['party_id'] = $byName->id;
                $bill['party_status'] = 'existing';
            }
        } else {
            $byGstin = $gstin ? Ledger::query()->where('gstin', $gstin)->where('party_type', PartyType::Customer->value)->limit(2)->get() : collect();
            if ($byGstin->count() === 1) {
                $bill['party_id'] = $byGstin->first()->id;
                $bill['party_status'] = 'gstin';
                $warnings[] = 'Client matched by GSTIN: '.$byGstin->first()->name.'.';
            } elseif (self::byName(Ledger::onlyTrashed(), $bill['party']) !== null) {
                $problems['party'] = 'A deleted ledger is named "'.$bill['party'].'". Restore or rename it first.';
            } else {
                $state = self::state($v['state']) ?? ($gstin ? State::query()->where('gst_code', substr($gstin, 0, 2))->first() : null) ?? self::state($v['place_of_supply']);
                if ($state === null) {
                    $problems['party'] = 'State of new client "'.$bill['party'].'" is not known.';
                } elseif ($gstin && ($e = GstinValidator::errors($gstin, $state->gst_code)) !== []) {
                    $problems['party'] = 'GSTIN of "'.$bill['party'].'": '.$e[0];
                } elseif (mb_strlen($bill['party']) > 150) {
                    $problems['party'] = 'Client name is longer than 150 characters.';
                } else {
                    $bill['party_status'] = 'new';
                    $bill['party_data'] = array_filter([
                        'name' => $bill['party'], 'gstin' => $gstin, 'state_id' => $state->id, 'address' => $v['address'],
                        'pincode' => $v['pincode'] !== null && strlen((string) $v['pincode']) === 6 ? $v['pincode'] : null,
                    ], fn ($x) => $x !== null && $x !== '');
                }
            }
        }

        $pos = self::state($v['place_of_supply']);
        // The tax the file charged decides local or other-state, whatever state the client has here:
        // CGST + SGST = supply in our state, IGST = supply to another state (Akash 24 Dec, bill SS/84).
        $partyState = $bill['party_data']['state_id'] ?? ($bill['party_id'] ? Ledger::query()->whereKey($bill['party_id'])->value('state_id') : null);
        $posId = (int) ($pos->id ?? $partyState ?? $company->state_id);
        $kind = self::taxKind($v['ledgers']);
        $fileState = self::state($v['state']);
        if ($bill['party_id'] !== null && $fileState !== null && $partyState !== null && (int) $partyState !== $fileState->id) {
            $here = State::query()->whereKey($partyState)->value('name');
            $warnings[] = "Client's state here is {$here}, the file says {$fileState->name}; the bill uses the file's GST. Check the client's state.";
        }
        if ($kind === 'local' && $posId !== (int) $company->state_id) {
            $posId = (int) $company->state_id;
        } elseif ($kind === 'other_state' && $posId === (int) $company->state_id) {
            $warnings[] = 'The file charged IGST but the place of supply is your own state; this bill gets CGST and SGST here.';
        }
        $pos = State::query()->find($posId);
        $bill['pos_state_id'] = $pos?->id;

        if ($v['sales_ledger'] !== null) {
            $bill['sales_ledger_id'] = Ledger::query()->where('name', $v['sales_ledger'])
                ->whereHas('group', fn ($q) => $q->whereIn('system_key', ['sales', 'direct_income']))->value('id');
        }

        // Lines.
        if ($v['items'] === []) {
            $problems['items'] = 'The bill has no items (accounting-only bills cannot be imported yet).';
        }
        $taxable = $company->isGstRegistered();
        $taxTotal = Money::sum(array_map(fn ($l) => $l['amount'], array_filter($v['ledgers'], fn ($l) => self::isTax($l['name']))));
        $itemsTotal = Money::sum(array_map(fn ($i) => $i['amount'], $v['items']));
        $results = [];
        foreach ($v['items'] as $item) {
            $line = $this->line($item, $taxTotal, $itemsTotal, $problems, $bill);
            if ($line === null) {
                continue;
            }
            $bill['lines'][] = $line;
            $state = (int) ($pos->id ?? $bill['party_data']['state_id'] ?? Ledger::query()->whereKey($bill['party_id'])->value('state_id') ?? $company->state_id);
            $gstRate = $taxable ? $line['gst_rate'] : '0';
            // The line amount in the file wins over qty × rate (it may have been rounded or typed): pick the rate that gives it.
            $in = new LineInput($line['qty'], $line['rate'], $line['discount'], $gstRate, $line['includes_tax']);
            if ($line['amount'] !== null && ! $this->gst->line($in, false)->taxable->isEqualTo(Money::round2($line['amount']))) {
                $line['rate'] = $this->gst->rateForTaxable($in, $line['amount']) ?? $line['rate'];
                $bill['lines'][array_key_last($bill['lines'])] = $line;
                $in = new LineInput($line['qty'], $line['rate'], $line['discount'], $gstRate, $line['includes_tax']);
            }
            $results[] = $this->gst->line($in, $state !== (int) $company->state_id);
        }
        if ($results !== []) {
            $t = $this->gst->totals($results, (bool) $company->setting('round_off'));
            $bill['total_here'] = Money::str($t->grandTotal);
            // Keep the file's round-off when it is under ₹1, so the total matches the bill as issued.
            if ($bill['file_total'] !== null) {
                $diff = Money::of($bill['file_total'])->minus($t->beforeRound);
                if ($diff->abs()->isLessThan(Money::of('1'))) {
                    $bill['round_off'] = Money::str($diff);
                    $bill['total_here'] = Money::str($t->beforeRound->plus($diff));
                }
            }
        }

        foreach ($v['ledgers'] as $l) {
            if (! self::isTax($l['name']) && ! str_contains(mb_strtolower($l['name']), 'round') && ! Money::of($l['amount'])->isZero()) {
                $warnings[] = 'Charge "'.$l['name'].'" ('.Money::str(Money::of($l['amount'])->abs()).') is not brought in; add it as an item if needed.';
            }
        }
        if ($bill['total_here'] !== null && $bill['file_total'] !== null
            && Money::of($bill['total_here'])->minus(Money::of($bill['file_total']))->abs()->isGreaterThan(Money::of(self::TOTAL_TOLERANCE))) {
            $warnings[] = 'Total in the file is '.Money::str($bill['file_total']).', here it comes to '.$bill['total_here'].'.';
        }

        $bill['problems'] = $bill['existing'] ? [] : $problems;
        $bill['warnings'] = $warnings;

        return $bill;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $problems
     * @param  array<string, mixed>  $bill
     * @return array<string, mixed>|null
     */
    private function line(array $item, BigDecimal $taxTotal, BigDecimal $itemsTotal, array &$problems, array &$bill): ?array
    {
        $name = (string) $item['name'];
        $amount = Money::of($item['amount']);
        $qty = Money::of($item['qty']);
        $rate = $item['rate'] !== '' ? (string) $item['rate'] : null;
        if (! $qty->isPositive()) {
            if ($amount->isPositive() && $rate === null) {
                $qty = Money::of('1');
                $rate = (string) $amount;
            } else {
                $problems['items'] ??= "No quantity for {$name}.";

                return null;
            }
        }
        $rate ??= (string) $amount->dividedBy($qty, 4, RoundingMode::HalfUp);

        $product = self::byName(Product::query()->with('unit'), $name);
        // Rate from the line; else the bill's tax / item total, rounded to an allowed rate; else the product's.
        $gstRate = $item['gst_rate'];
        if ($gstRate === null && $itemsTotal->isPositive() && $taxTotal->isPositive()) {
            $gstRate = (string) $taxTotal->multipliedBy(100)->dividedBy($itemsTotal, 0, RoundingMode::HalfUp);
        }
        $gstRate ??= $product !== null ? (string) $product->gst_rate : '0';
        if (! VoucherService::isAllowedRate($gstRate)) {
            $problems['items'] ??= "GST {$gstRate}% on {$name} is not an allowed rate.";

            return null;
        }

        $newProduct = null;
        if ($product === null) {
            if (self::byName(Product::onlyTrashed(), $name) !== null) {
                $problems['items'] ??= "A deleted product is named \"{$name}\". Restore or rename it first.";

                return null;
            }
            if (mb_strlen($name) > 150) {
                $problems['items'] ??= "Item name \"{$name}\" is longer than 150 characters.";

                return null;
            }
            $hsn = $item['hsn'] !== null && preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', (string) $item['hsn']) ? (string) $item['hsn'] : null;
            $newProduct = [
                'name' => $name, 'unit_code' => $item['unit'], 'hsn_sac' => $hsn, 'gst_rate' => (string) Money::round2($gstRate),
                'type' => $hsn !== null && str_starts_with($hsn, '99') ? 'service' : 'goods', 'sales_rate' => (string) Money::round2($rate),
            ];
            if (! in_array($name, $bill['new_products'], true)) {
                $bill['new_products'][] = $name;
            }
        }

        return [
            'name' => $name, 'product_id' => $product?->id, 'new_product' => $newProduct,
            'goods' => $product !== null ? $product->type !== 'service' : $newProduct['type'] === 'goods',
            'description' => $item['description'], 'qty' => (string) Money::round3($qty), 'rate' => $rate,
            'discount' => (string) Money::round2($item['discount']), 'gst_rate' => (string) Money::round2($gstRate),
            'hsn' => $item['hsn'], 'includes_tax' => $product !== null && (bool) $product->rate_includes_tax,
            'amount' => $amount->isPositive() ? (string) Money::round2($amount) : null,
        ];
    }

    /**
     * Negative stock off: each goods line must have stock on the bill date, counting earlier bills in the file.
     *
     * @param  array<string, mixed>  $bill
     * @param  array<string, BigDecimal>  $used
     */
    private function checkStock(array &$bill, array &$used): void
    {
        $need = [];
        foreach ($bill['lines'] as $line) {
            if ($line['goods']) {
                $need['p:'.$line['name']] = ($need['p:'.$line['name']] ?? BigDecimal::zero())->plus(Money::of($line['qty']));
            }
        }
        foreach ($need as $key => $qty) {
            $name = substr($key, 2);
            $line = collect($bill['lines'])->firstWhere('name', $name);
            $have = BigDecimal::zero();
            if ($line['product_id'] !== null) {
                $have = Money::of((string) StockMovement::query()->where('product_id', $line['product_id'])->where('date', '<=', $bill['date'])
                    ->selectRaw("COALESCE(SUM(CASE WHEN direction='in' THEN qty ELSE -qty END), 0) as q")->value('q'));
            }
            $have = $have->minus($used[$key] ?? BigDecimal::zero());
            if ($qty->isGreaterThan($have)) {
                $bill['problems']['stock'] = "Not enough stock of {$name}: the bill needs ".self::qty($qty).', '
                    .self::qty($have->isNegative() ? BigDecimal::zero() : $have).' in stock. Enter opening stock or purchases first, or turn on "Allow negative stock" in company settings.';

                return;
            }
        }
        foreach ($need as $key => $qty) {
            $used[$key] = ($used[$key] ?? BigDecimal::zero())->plus($qty);
        }
    }

    /** @param array<string, mixed> $bill */
    private function write(Company $company, array $bill, ?User $user): void
    {
        $partyId = $bill['party_id'];
        if ($partyId === null && $bill['party_status'] !== 'cash') {
            // A client added by an earlier bill of this import.
            $earlier = self::byName(Ledger::query()->where('party_type', PartyType::Customer->value), $bill['party']);
            $partyId = $earlier !== null ? $earlier->id : $this->ledgers->save($bill['party_data'], null, PartyType::Customer)->id;
        }

        $items = [];
        foreach ($bill['lines'] as $line) {
            $productId = $line['product_id'] ?? self::byName(Product::query(), $line['name'])?->id;
            if ($productId === null) {
                $np = $line['new_product'];
                $productId = $this->products->save([
                    'name' => $np['name'], 'unit_id' => self::unit($np['unit_code'])->id, 'hsn_sac' => $np['hsn_sac'],
                    'gst_rate' => $np['gst_rate'], 'type' => $np['type'], 'sales_rate' => $np['sales_rate'],
                ])->id;
            }
            $items[] = [
                'product_id' => $productId, 'description' => $line['description'], 'qty' => $line['qty'], 'rate' => $line['rate'],
                'discount_pct' => $line['discount'], 'gst_rate' => $line['gst_rate'], 'hsn_sac' => $line['hsn'],
            ];
        }

        $in = VoucherInput::fromArray(VoucherType::Sales, array_filter([
            'date' => $bill['date'], 'party_ledger_id' => $partyId, 'place_of_supply_state_id' => $bill['pos_state_id'],
            'main_ledger_id' => $bill['sales_ledger_id'], 'billing_name' => $bill['billing_name'], 'billing_address' => $bill['billing_address'], 'narration' => $bill['narration'] !== null ? mb_substr($bill['narration'], 0, 1000) : null,
            'items' => $items,
        ], fn ($x) => $x !== null));
        $in = new VoucherInput(...[...get_object_vars($in), 'voucherNumber' => $bill['number'], 'importedNumber' => true, 'roundOff' => $bill['round_off']]);
        $this->vouchers->create($company, $in, $user);
    }

    /** @param array<string, mixed> $b @return array<string, mixed> */
    private static function previewRow(array $b): array
    {
        return [
            'row' => $b['row'],
            'ok' => $b['ok'],
            'existing' => $b['existing'],
            'number' => $b['number'],
            'date' => $b['date'] !== null ? date('d-m-Y', (int) strtotime((string) $b['date'])) : null,
            'party' => $b['party'],
            'party_status' => $b['party_status'],
            'items' => count($b['lines']),
            'new_products' => count($b['new_products']),
            'file_total' => $b['file_total'] !== null ? Money::str($b['file_total']) : null,
            'total' => $b['total_here'],
            'status' => $b['existing'] ? 'Already in your books' : ($b['ok'] ? 'Ready' : 'Has problems'),
            'notes' => implode(' ', array_merge(array_values($b['problems']), $b['warnings'])),
        ];
    }

    private static function qty(BigDecimal $q): string
    {
        $s = (string) Money::round3($q);

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    private static function company(Import $import): Company
    {
        return Company::query()->findOrFail($import->company_id);
    }

    /**
     * The record with this name, ignoring case and spaces ("Balaji  Wafers  Pvt  Ltd" = "Balaji Wafers Pvt Ltd").
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel|null
     */
    private static function byName(Builder $query, string $name): ?Model
    {
        $exact = (clone $query)->where('name', $name)->first();
        if ($exact !== null) {
            return $exact;
        }
        $key = mb_strtolower((string) preg_replace('/\s+/u', '', $name));

        return $key === '' ? null : $query->whereRaw("LOWER(REPLACE(name, ' ', '')) = ?", [$key])->first();
    }

    /** Tally's cash ledger, or a cash-in-hand ledger here. */
    private static function isCashLedger(string $party, ?Ledger $here): bool
    {
        if ($here !== null) {
            $here->loadMissing('group');

            return $here->party_type === null && $here->group?->system_key === 'cash_in_hand';
        }

        return in_array(mb_strtolower(trim($party)), ['cash', 'cash in hand', 'cash-in-hand'], true);
    }

    /**
     * "local" when the file charged CGST/SGST, "other_state" when it charged IGST, null when it shows no GST.
     *
     * @param  list<array{name:string, amount:string}>  $ledgers
     */
    private static function taxKind(array $ledgers): ?string
    {
        $local = $igst = false;
        foreach ($ledgers as $l) {
            if (Money::of($l['amount'])->isZero()) {
                continue;
            }
            if (preg_match('/\bigst\b|integrated tax/i', $l['name'])) {
                $igst = true;
            } elseif (preg_match('/\b(c|s|ut)gst\b|central tax|state tax|union territory tax/i', $l['name'])) {
                $local = true;
            }
        }

        return $local && ! $igst ? 'local' : ($igst && ! $local ? 'other_state' : null);
    }

    private static function isTax(string $ledger): bool
    {
        return (bool) preg_match('/\b(c|s|i|ut)?gst\b|integrated tax|central tax|state tax|\bcess\b/i', $ledger);
    }

    private static function state(?string $name): ?State
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        return State::query()->where('name', trim($name))->first();
    }

    /** The unit named in the file ("Nos", "Pcs", "Kgs"); unknown units are added for this company. */
    private static function unit(?string $code): Unit
    {
        $code = trim((string) $code);
        if ($code === '') {
            return Unit::query()->where('code', 'NOS')->firstOrFail();
        }
        $aliases = ['NO' => 'NOS', 'NO.' => 'NOS', 'NUMBERS' => 'NOS', 'PC' => 'PCS', 'PIECES' => 'PCS', 'KGS' => 'KG', 'KILOGRAMS' => 'KG', 'MTRS' => 'MTR', 'LTRS' => 'LTR', 'BOXES' => 'BOX', 'SETS' => 'SET', 'PAIRS' => 'PAIR'];
        $upper = mb_strtoupper($code);
        $upper = $aliases[$upper] ?? $upper;
        $unit = Unit::query()->where(fn ($q) => $q->where('code', $upper)->orWhere('name', $code)->orWhere('uqc', $upper))->orderByRaw('company_id IS NULL DESC')->first();

        return $unit ?? Unit::query()->create(['code' => mb_substr($upper, 0, 10), 'name' => mb_substr($code, 0, 50), 'uqc' => 'OTH', 'decimals' => 2]);
    }
}
