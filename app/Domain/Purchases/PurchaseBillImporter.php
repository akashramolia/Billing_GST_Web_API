<?php

declare(strict_types=1);

namespace App\Domain\Purchases;

use App\Actions\Masters\LedgerActions;
use App\Actions\Masters\ProductActions;
use App\Domain\Accounting\ItemInput;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\BankStatements\StatementPdf;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\GstinValidator;
use App\Domain\Gst\LineInput;
use App\Domain\Gst\LineResult;
use App\Enums\PartyType;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\State;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Purchase bill from the supplier's PDF (module 29, T-247): read() gives a draft to check, save() makes the purchase
 * through VoucherService. Nothing is stored in between, and the PDF is not kept.
 *
 * Supplier and products are named in the draft by their name: a name that is not in the masters is added on save.
 * Loading, freight and the like (`charge`) are booked to an expense ledger instead, also named by its name (T-273).
 *
 * @phpstan-type DraftItem array{name: string, bill_name: string, description: ?string, hsn_sac: ?string, unit_id: ?int, charge: bool, ledger: ?string, qty: string, rate: string, discount_pct: string, gst_rate: ?string}
 * @phpstan-type Draft array{client_uuid: string, supplier: array{name: string, gstin: ?string, address: ?string, pincode: ?string}, bill_no: string, bill_date: ?string, date: ?string, items: list<DraftItem>, printed: array{total: ?string, igst: ?string, cgst: ?string}, buyer_gstins: list<string>}
 */
final class PurchaseBillImporter
{
    private const UNITS = [
        'NO' => 'NOS', 'NUMBER' => 'NOS', 'PC' => 'PCS', 'PIECE' => 'PCS', 'KGS' => 'KG', 'KILO' => 'KG', 'GMS' => 'GM', 'GRAM' => 'GM', 'LTRS' => 'LTR', 'LITRE' => 'LTR', 'LIT' => 'LTR',
        'MTRS' => 'MTR', 'METER' => 'MTR', 'METRE' => 'MTR', 'BOXES' => 'BOX', 'PKTS' => 'PKT', 'PACKET' => 'PKT', 'PACK' => 'PKT', 'DOZEN' => 'DOZ', 'DZN' => 'DOZ', 'BOTTLE' => 'BTL', 'CARTON' => 'CTN',
    ];

    public function __construct(
        private readonly BillParser $parser,
        private readonly GstCalculator $gst,
        private readonly VoucherService $vouchers,
        private readonly LedgerActions $ledgers,
        private readonly ProductActions $products,
        private readonly ChargeLedgers $charges,
    ) {}

    /** @return Draft */
    public function read(Company $company, string $content): array
    {
        try {
            $pdf = StatementPdf::open($content, []);
        } catch (DomainException) {
            throw new DomainException('This PDF could not be read. Ask the supplier for the PDF made by their billing software.', 'BILL_UNREADABLE');
        }
        if ($pdf === null) {
            throw new DomainException('This PDF has a password. Ask the supplier for one without a password.', 'BILL_LOCKED');
        }
        $bill = $this->parser->parse($pdf, GstinValidator::normalize($company->gstin), $company->name);
        $supplier = $this->knownSupplier($bill['supplier']['gstin'], (string) $bill['supplier']['name']);
        $name = $supplier->name ?? (string) $bill['supplier']['name'];
        if ($supplier === null && $name !== '' && Ledger::withTrashed()->where('name', $name)->exists()) {
            $name = mb_substr($name, 0, 139).' (Supplier)'; // the same firm is already saved as a customer
        }

        return [
            'client_uuid' => (string) Str::uuid(),
            'supplier' => ['name' => $name] + $bill['supplier'],
            'bill_no' => (string) $bill['bill_no'],
            'bill_date' => $bill['bill_date'],
            'date' => $bill['bill_date'],
            'items' => array_map(function (array $i) use ($supplier): array {
                $charge = $i['charge'] || $this->charges->booked($i['name'], $supplier) !== null;
                $product = $charge ? null : $this->knownProduct($i['name'], $supplier);

                return [
                    'name' => $product->name ?? $i['name'], 'bill_name' => $i['name'], 'description' => $i['description'],
                    'hsn_sac' => $i['hsn_sac'], 'unit_id' => $product->unit_id ?? self::unitId($i['unit'], $charge), 'charge' => $charge,
                    'ledger' => $charge ? $this->charges->suggest($i['name'], $supplier) : null,
                    'qty' => $i['qty'], 'rate' => $i['rate'], 'discount_pct' => $i['discount_pct'],
                    'gst_rate' => $i['gst_rate'] ?? ($product !== null ? (string) Money::of($product->gst_rate)->strippedOfTrailingZeros() : null),
                ];
            }, $bill['items']),
            'printed' => ['total' => $bill['printed']['total'], 'igst' => $bill['printed']['igst'], 'cgst' => $bill['printed']['cgst']],
            'buyer_gstins' => $bill['buyer_gstins'],
        ];
    }

    /**
     * The bill as it will be saved, and what to look at before saving. Problems stop the save, warnings do not.
     *
     * @param  Draft  $draft
     * @return array{lines: list<array{taxable: string, tax: string, total: string, product_id: ?int, ledger_id: ?int, ledger_name: ?string}>, totals: array{qty: string, taxable: string, cgst: string, sgst: string, igst: string, round_off: string, total: string}, matches: ?bool, supplier_id: ?int, problems: list<string>, warnings: list<string>, voucher_id: ?int}
     */
    public function check(Company $company, array $draft): array
    {
        $problems = [];
        $warnings = [];
        $supplierName = trim($draft['supplier']['name']);
        $ledger = $supplierName === '' ? null : Ledger::query()->where('name', $supplierName)->first();
        if ($supplierName === '') {
            $problems[] = 'Type the supplier name.';
        } elseif ($ledger !== null && $ledger->party_type !== PartyType::Supplier) {
            $problems[] = $ledger->name.' is saved as '.($ledger->party_type === PartyType::Customer ? 'a customer' : 'a ledger').', not a supplier. Type another name, for example "'.$ledger->name.' (Supplier)".';
        }
        if (trim($draft['bill_no']) === '') {
            $problems[] = 'Type the supplier bill no.';
        }
        if (empty($draft['date'])) {
            $problems[] = 'Choose the purchase date.';
        }
        if ($draft['items'] === []) {
            $problems[] = 'Add at least one line.';
        }
        $existing = $ledger === null || $draft['bill_no'] === '' ? null : Voucher::query()->posted()->whereIn('voucher_type', VoucherType::inputTaxValues())
            ->where('party_ledger_id', $ledger->id)->where('reference_no', trim($draft['bill_no']))->latest('id')->first();
        if ($existing !== null) {
            $warnings[] = 'Bill '.$existing->reference_no.' of '.$ledger->name.' is already in your books as '.$existing->voucher_number.' ('.$existing->date->format('d-m-Y').').';
        }

        $interstate = ($this->supplierState($draft, $ledger) ?? $company->state_id) !== $company->state_id;
        $lines = [];
        $results = [];
        foreach ($draft['items'] as $n => $item) {
            $at = 'Line '.($n + 1).': ';
            $rate = $item['gst_rate'];
            foreach (['qty' => 'quantity', 'rate' => 'rate', 'discount_pct' => 'discount'] as $k => $label) {
                if (! self::isNumber($item[$k]) || ($k === 'qty' && ! Money::of($item[$k])->isPositive()) || ($k === 'discount_pct' && Money::of($item[$k])->isGreaterThan(100))) {
                    $problems[] = $at.'the '.$label.' is not right.';
                    $item[$k] = '0';
                }
            }
            $charge = $item['charge'] ? $this->chargeLedger($item, $ledger) : null;
            $account = $charge === null ? null : Ledger::query()->where('name', $charge)->first();
            if ($account !== null && ! $this->charges->all()->contains('id', $account->id)) {
                $problems[] = $at.$account->name.' is not an expense ledger in use. Choose another ledger for this charge.';
            }
            if ($charge === null && trim($item['name']) === '') {
                $problems[] = $at.'type the product name.';
            }
            if ($rate === null || $rate === '') {
                $problems[] = $at.'choose the GST %.';
                $rate = '0';
            } elseif (! self::isNumber($rate) || ! VoucherService::isAllowedRate($rate)) {
                $problems[] = $at.'GST '.$rate.'% is not in your GST tax masters. Add it there, or choose another rate.';
                $rate = '0';
            }
            $r = $this->gst->line(new LineInput($item['qty'], $item['rate'], $item['discount_pct'], $rate), $interstate);
            $results[] = $r;
            if ($charge !== null && ! $r->taxable->isPositive()) {
                $problems[] = $at.'the amount of a charge must be more than zero.';
            }
            $product = $charge !== null || trim($item['name']) === '' ? null : Product::query()->where('name', trim($item['name']))->first();
            $lines[] = ['taxable' => (string) $r->taxable, 'tax' => (string) $r->cgst->plus($r->sgst)->plus($r->igst), 'total' => (string) $r->total, 'product_id' => $product?->id, 'ledger_id' => $account?->id, 'ledger_name' => $charge];
        }

        [$roundOff, $total, $matches] = $this->total($company, $draft, $results);
        if ($matches === false) {
            $warnings[] = 'The PDF says ₹ '.Money::format($draft['printed']['total']).' but these lines come to ₹ '.Money::format($total).'. Compare quantity, rate and GST % with the PDF.';
        } elseif ($matches === null) {
            $warnings[] = 'No bill total was found in the PDF, so compare the total with the PDF yourself.';
        }
        $own = GstinValidator::normalize($company->gstin);
        if ($own !== null && $draft['buyer_gstins'] !== [] && ! in_array($own, $draft['buyer_gstins'], true)) {
            $warnings[] = 'This bill is made out to GSTIN '.$draft['buyer_gstins'][0].', not to '.$company->name.' ('.$own.').';
        }
        if (($draft['printed']['igst'] !== null && Money::of($draft['printed']['igst'])->isPositive()) !== $interstate && ($draft['printed']['igst'] ?? $draft['printed']['cgst']) !== null) {
            $warnings[] = $interstate ? 'The PDF shows CGST and SGST, but the supplier is in another state, so this will be saved with IGST.' : 'The PDF shows IGST, but the supplier is in your state, so this will be saved with CGST and SGST.';
        }
        $sum = fn (string $k): string => Money::str(Money::sum(array_map(fn (LineResult $r): BigDecimal => $r->{$k}, $results)));

        return [
            'lines' => $lines,
            'totals' => [
                'qty' => (string) Money::sum(array_map(fn (array $i): string => ! $i['charge'] && self::isNumber($i['qty']) ? $i['qty'] : '0', $draft['items']))->strippedOfTrailingZeros(),
                'taxable' => $sum('taxable'), 'cgst' => $sum('cgst'), 'sgst' => $sum('sgst'), 'igst' => $sum('igst'),
                'round_off' => Money::str($roundOff), 'total' => Money::str($total),
            ],
            'matches' => $matches, 'supplier_id' => $ledger?->id, 'problems' => $problems, 'warnings' => $warnings, 'voucher_id' => $existing?->id,
        ];
    }

    /** @param Draft $draft */
    public function save(Company $company, array $draft, ?User $user): Voucher
    {
        $saved = Voucher::query()->where('client_uuid', $draft['client_uuid'])->first();
        if ($saved !== null) {
            $saved->wasRecentlyCreated = false;

            return $saved;
        }
        $check = $this->check($company, $draft);
        if ($check['problems'] !== []) {
            throw new DomainException($check['problems'][0], 'VALIDATION_FAILED');
        }

        return DB::transaction(function () use ($company, $draft, $check, $user): Voucher {
            $state = $this->supplierState($draft, null);
            $supplier = $check['supplier_id'] !== null ? Ledger::query()->findOrFail($check['supplier_id']) : $this->ledgers->save([
                'name' => trim($draft['supplier']['name']), 'gstin' => $draft['supplier']['gstin'], 'address' => $draft['supplier']['address'],
                'pincode' => $draft['supplier']['pincode'], 'state_id' => $state ?? $company->state_id,
            ], null, PartyType::Supplier);

            $items = [];
            foreach ($draft['items'] as $item) {
                if ($item['charge']) {
                    $items[] = new ItemInput(
                        ledgerId: $this->charges->findOrCreate($this->chargeLedger($item, $supplier))->id,
                        description: mb_substr(trim($item['bill_name']) ?: trim($item['name']), 0, 255) ?: null,
                        qty: $item['qty'], rate: $item['rate'], discountPct: $item['discount_pct'], gstRate: $item['gst_rate'], hsnSac: $item['hsn_sac'],
                    );

                    continue;
                }
                $name = trim($item['name']);
                $product = Product::query()->where('name', $name)->first() ?? $this->products->save([
                    'name' => $name, 'type' => str_starts_with((string) $item['hsn_sac'], '99') ? Product::TYPE_SERVICE : Product::TYPE_GOODS,
                    'unit_id' => Unit::query()->whereKey($item['unit_id'])->value('id') ?? self::unitId(null, false),
                    'hsn_sac' => $item['hsn_sac'], 'gst_rate' => $item['gst_rate'], 'purchase_rate' => $item['rate'],
                ]);
                // The supplier's own name for it stays on the line; the next bill finds the product by it.
                $own = strcasecmp($name, trim($item['bill_name'])) === 0 ? null : trim($item['bill_name']);
                $items[] = new ItemInput(
                    productId: $product->id,
                    description: ($own ?? $item['description']) === null ? null : mb_substr(implode(' - ', array_filter([$own, $item['description']])), 0, 255),
                    qty: $item['qty'], rate: $item['rate'], discountPct: $item['discount_pct'], gstRate: $item['gst_rate'], hsnSac: $item['hsn_sac'],
                );
            }

            return $this->vouchers->create($company, new VoucherInput(
                type: VoucherType::Purchase, date: (string) $draft['date'], items: $items, partyLedgerId: $supplier->id,
                referenceNo: trim($draft['bill_no']), referenceDate: $draft['bill_date'] ?: null,
                placeOfSupplyStateId: $supplier->state_id ?? $state,
                clientUuid: $draft['client_uuid'],
                roundOff: $check['matches'] === true ? $check['totals']['round_off'] : null,
            ), $user);
        });
    }

    /**
     * Round-off and total: the supplier's own when our figures agree with the bill within a rupee.
     *
     * @param  Draft  $draft
     * @param  list<LineResult>  $results
     * @return array{0: BigDecimal, 1: BigDecimal, 2: ?bool}
     */
    private function total(Company $company, array $draft, array $results): array
    {
        $t = $this->gst->totals($results, (bool) $company->setting('round_off'));
        if ($draft['printed']['total'] === null || ! self::isNumber($draft['printed']['total'])) {
            return [$t->roundOff, $t->grandTotal, null];
        }
        $printed = Money::round2($draft['printed']['total']);
        $off = $printed->minus($t->beforeRound);

        return $off->abs()->isLessThan(1) ? [$off, $printed, true] : [$t->roundOff, $t->grandTotal, false];
    }

    /** Name of the ledger a charge line goes to: the one chosen, else the one that fits. @param DraftItem $item */
    private function chargeLedger(array $item, ?Ledger $supplier): string
    {
        return $item['ledger'] ?? $this->charges->suggest(trim($item['bill_name']) ?: trim($item['name']), $supplier);
    }

    /** State of the supplier: saved on the ledger, else from the GSTIN. @param Draft $draft */
    private function supplierState(array $draft, ?Ledger $ledger): ?int
    {
        if ($ledger?->state_id !== null) {
            return $ledger->state_id;
        }
        $gstin = GstinValidator::normalize($draft['supplier']['gstin']);

        return $gstin === null ? null : State::query()->where('gst_code', substr($gstin, 0, 2))->value('id');
    }

    private function knownSupplier(?string $gstin, string $name): ?Ledger
    {
        $suppliers = Ledger::query()->where('party_type', PartyType::Supplier->value);
        if ($gstin !== null) {
            $found = (clone $suppliers)->where('gstin', $gstin)->orderByDesc('is_active')->first();
            if ($found !== null) {
                return $found;
            }
        }
        $key = self::key($name);

        // The same name with another GSTIN is another branch or firm.
        return $key === '' ? null : $suppliers->get()->first(fn (Ledger $l): bool => self::key($l->name) === $key && ($gstin === null || empty($l->gstin)));
    }

    /** What this supplier's name for it was saved as before, else a product with that name (spaces and signs apart). */
    private function knownProduct(string $name, ?Ledger $supplier): ?Product
    {
        if ($supplier !== null) {
            $before = VoucherItem::query()->whereNotNull('product_id')
                ->where(fn ($q) => $q->where('description', $name)->orWhere('description', 'like', addcslashes($name, '%_\\').' - %'))
                ->whereHas('voucher', fn ($q) => $q->where('voucher_type', VoucherType::Purchase->value)->where('party_ledger_id', $supplier->id))
                ->latest('id')->first();
            $product = $before === null ? null : Product::query()->find($before->product_id);
            if ($product !== null) {
                return $product;
            }
        }
        $exact = Product::query()->where('name', $name)->first();
        if ($exact !== null) {
            return $exact;
        }
        $key = self::key($name);
        $id = $key === '' ? null : Product::query()->pluck('name', 'id')->search(fn (string $n): bool => self::key($n) === $key);

        return $id ? Product::query()->find($id) : null;
    }

    private static function key(string $name): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $name));
    }

    private static function unitId(?string $unit, bool $charge): ?int
    {
        $code = strtoupper(trim((string) $unit, ' .'));
        $code = self::UNITS[$code] ?? self::UNITS[rtrim($code, 'S')] ?? $code;
        $units = Unit::query()->get(['id', 'code', 'uqc']);

        return ($units->firstWhere('code', $code) ?? $units->firstWhere('uqc', $code) ?? $units->firstWhere('code', $charge ? 'NOS' : 'PCS'))?->id;
    }

    private static function isNumber(string $value): bool
    {
        try {
            return preg_match('/^\d{1,12}(\.\d{1,6})?$/', trim($value)) === 1 && ! BigDecimal::of(trim($value))->isNegative();
        } catch (MathException) {
            return false;
        }
    }

    /**
     * A draft that came back from the browser or the app, with every key present.
     *
     * @param  array<string, mixed>  $a
     * @return Draft
     */
    public static function draft(array $a): array
    {
        $s = fn (array $from, string $k): ?string => isset($from[$k]) && is_scalar($from[$k]) && trim((string) $from[$k]) !== '' ? trim((string) $from[$k]) : null;
        $supplier = (array) ($a['supplier'] ?? []);
        $printed = (array) ($a['printed'] ?? []);

        return [
            'client_uuid' => $s($a, 'client_uuid') ?? (string) Str::uuid(),
            'supplier' => ['name' => $s($supplier, 'name') ?? '', 'gstin' => $s($supplier, 'gstin'), 'address' => $s($supplier, 'address'), 'pincode' => $s($supplier, 'pincode')],
            'bill_no' => $s($a, 'bill_no') ?? '', 'bill_date' => $s($a, 'bill_date'), 'date' => $s($a, 'date'),
            'items' => array_values(array_map(function ($row) use ($s): array {
                $row = (array) $row;

                return [
                    'name' => $s($row, 'name') ?? '', 'bill_name' => $s($row, 'bill_name') ?? $s($row, 'name') ?? '', 'description' => $s($row, 'description'),
                    'hsn_sac' => $s($row, 'hsn_sac'), 'unit_id' => $s($row, 'unit_id') === null ? null : (int) $s($row, 'unit_id'), 'charge' => (bool) ($row['charge'] ?? false), 'ledger' => $s($row, 'ledger'),
                    'qty' => $s($row, 'qty') ?? '', 'rate' => $s($row, 'rate') ?? '', 'discount_pct' => $s($row, 'discount_pct') ?? '0', 'gst_rate' => $s($row, 'gst_rate'),
                ];
            }, (array) ($a['items'] ?? []))),
            'printed' => ['total' => $s($printed, 'total'), 'igst' => $s($printed, 'igst'), 'cgst' => $s($printed, 'cgst')],
            'buyer_gstins' => array_values(array_filter((array) ($a['buyer_gstins'] ?? []), is_string(...))),
        ];
    }
}
