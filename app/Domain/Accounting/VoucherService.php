<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\LineInput;
use App\Domain\Gst\LineResult;
use App\Domain\Gst\Portal\PortalDocuments;
use App\Domain\TallySync\TallyOutbox;
use App\Enums\DrCr;
use App\Enums\GroupNature;
use App\Enums\PaymentMode;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\GstRate;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Salesman;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Create / edit / cancel / duplicate / calculate for all voucher types
 * (docs/modules/10-voucher-engine.md). Used by web and API alike.
 */
final class VoucherService
{
    public function __construct(
        private readonly GstCalculator $gst,
        private readonly PostingEngine $posting,
        private readonly VoucherNumberService $numbers,
        private readonly MonthLockService $monthLocks,
        private readonly TallyOutbox $tally,
        private readonly PortalDocuments $portal,
    ) {}

    /**
     * Compute lines and totals without saving.
     *
     * @return array{is_interstate: bool, place_of_supply_state_id: int|null, items: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function calculate(Company $company, VoucherInput $in): array
    {
        [$lines, $totals, $interstate, $pos] = $this->compute($company, $in);

        return [
            'is_interstate' => $interstate,
            'place_of_supply_state_id' => $pos,
            'items' => array_map(fn (array $l) => array_map(fn ($v) => $v instanceof BigDecimal ? (string) $v : $v, $l), $lines),
            'totals' => array_map(fn ($v) => (string) $v, $totals),
        ];
    }

    public function create(Company $company, VoucherInput $in, ?User $user): Voucher
    {
        if ($in->clientUuid !== null) {
            $existing = Voucher::query()->where('client_uuid', $in->clientUuid)->first();
            if ($existing !== null) {
                $existing->wasRecentlyCreated = false;

                return $existing;
            }
        }

        $fy = $this->financialYearFor($company, $in->date);

        return DB::transaction(function () use ($company, $in, $user, $fy): Voucher {
            [$series, $seq, $number] = $in->voucherNumber !== null
                ? ($in->importedNumber ? $this->numbers->keep($fy, $in->type, $in->voucherNumber) : $this->numbers->typed($fy, $in->type, $in->voucherNumber))
                : $this->numbers->next($fy, $in->type, $in->seriesId);

            $voucher = new Voucher;
            $voucher->voucher_type = $in->type;
            $voucher->financial_year_id = $fy->id;
            $voucher->series_id = $series->id;
            $voucher->number_seq = $seq;
            $voucher->voucher_number = $number;
            $voucher->client_uuid = $in->clientUuid;
            $voucher->status = VoucherStatus::Posted;
            $voucher->created_by = $user?->id;

            $this->fillAndPost($company, $voucher, $in, $user);
            $voucher->wasRecentlyCreated = true;
            Audit::log($voucher, 'created', null, $user);
            $this->tally->saved($voucher);

            return $voucher;
        });
    }

    public function update(Company $company, Voucher $voucher, VoucherInput $in, ?User $user): Voucher
    {
        if ($voucher->isCancelled()) {
            throw new DomainException('A cancelled voucher cannot be edited.', 'VOUCHER_CANCELLED');
        }
        if ($in->type !== $voucher->voucher_type) {
            throw new DomainException('Voucher type cannot be changed.', 'VALIDATION_FAILED');
        }
        $this->tally->assertEditable($voucher);
        $this->assertNotBilled($voucher);
        $this->portal->assertChangeable($voucher);
        if ($in->mirror === null && $voucher->items->contains(fn (VoucherItem $i) => $i->isOtherCharge($voucher))) {
            throw new DomainException('This bill came from Tally with extra charges, which cannot be edited here. Cancel it and make a new one instead.', 'VALIDATION_FAILED');
        }
        $oldFy = $voucher->financialYear()->firstOrFail();
        if ($oldFy->is_locked) {
            throw DomainException::fyLocked($oldFy->label);
        }
        $this->monthLocks->assertOpen($voucher->company_id, $voucher->date->toDateString());
        $newFy = $this->financialYearFor($company, $in->date);
        if ($newFy->id !== $oldFy->id) {
            throw new DomainException('Moving a voucher to another financial year is not allowed.', 'VALIDATION_FAILED');
        }

        $this->editingId = $voucher->id;

        return DB::transaction(function () use ($company, $voucher, $in, $user, $oldFy): Voucher {
            $before = Audit::snapshot($voucher);
            $this->posting->unpost($voucher, keepBills: true);
            $voucher->updated_by = $user?->id;
            // T-226: a changed bill number; a form or app build that does not send one keeps the number.
            if ($in->voucherNumber !== null && trim($in->voucherNumber) !== $voucher->voucher_number) {
                [$series, $voucher->number_seq, $voucher->voucher_number] = $in->importedNumber
                    ? $this->numbers->keep($oldFy, $in->type, $in->voucherNumber, $voucher)
                    : $this->numbers->typed($oldFy, $in->type, $in->voucherNumber, $voucher);
                $voucher->series_id = $series->id;
            }
            $this->fillAndPost($company, $voucher, $in, $user);
            Audit::log($voucher, 'updated', $before, $user);
            $this->tally->saved($voucher);

            return $voucher;
        });
    }

    public function cancel(Voucher $voucher, string $reason, ?User $user): Voucher
    {
        if ($voucher->isCancelled()) {
            return $voucher;
        }
        $this->tally->assertEditable($voucher);
        $this->assertNotBilled($voucher);
        $this->portal->assertChangeable($voucher);
        $fy = $voucher->financialYear()->firstOrFail();
        if ($fy->is_locked) {
            throw DomainException::fyLocked($fy->label);
        }
        $this->monthLocks->assertOpen($voucher->company_id, $voucher->date->toDateString());

        return DB::transaction(function () use ($voucher, $reason, $user): Voucher {
            $before = Audit::snapshot($voucher);
            $this->posting->unpost($voucher);
            $voucher->status = VoucherStatus::Cancelled;
            $voucher->cancelled_at = now();
            $voucher->cancel_reason = $reason;
            $voucher->updated_by = $user?->id;
            $voucher->save();
            $this->setSources($voucher, []);
            Audit::log($voucher, 'cancelled', $before, $user);
            $this->tally->cancelled($voucher);

            return $voucher;
        });
    }

    /**
     * Delete a voucher Tally-style (T-069, Akash 17 Dec): postings, stock and bills are removed and the
     * voucher row is deleted. Its number is never reused (series counter only moves forward) and a full
     * snapshot stays in the audit log.
     */
    public function delete(Voucher $voucher, ?User $user): void
    {
        $this->tally->assertEditable($voucher);
        $this->assertNotBilled($voucher);
        $this->portal->assertDeletable($voucher);
        $fy = $voucher->financialYear()->firstOrFail();
        if ($fy->is_locked) {
            throw DomainException::fyLocked($fy->label);
        }
        $this->monthLocks->assertOpen($voucher->company_id, $voucher->date->toDateString());
        $notes = Voucher::query()->where('original_voucher_id', $voucher->id)->pluck('voucher_number');
        if ($notes->isNotEmpty()) {
            throw new DomainException('Credit/debit notes are linked to this voucher ('.$notes->implode(', ').'). Delete those first.', 'VOUCHER_HAS_NOTES');
        }

        DB::transaction(function () use ($voucher, $user): void {
            $before = Audit::snapshot($voucher);
            if (! $voucher->isCancelled()) {
                $this->posting->unpost($voucher);
            }
            BillReference::query()->where('voucher_id', $voucher->id)->delete();
            $this->setSources($voucher, []);
            Audit::log($voucher, 'deleted', $before, $user);
            $this->tally->deleted($voucher);
            $voucher->delete();
        });
    }

    /** Prefilled, unsaved payload copied from a voucher (module 10). @return array<string, mixed> */
    public function duplicatePayload(Voucher $voucher): array
    {
        $voucher->loadMissing('items');

        return [
            'voucher_type' => $voucher->voucher_type->value,
            'date' => CarbonImmutable::now()->toDateString(),
            'party_ledger_id' => $voucher->party_ledger_id,
            'cash_bank_ledger_id' => $voucher->cash_bank_ledger_id,
            'main_ledger_id' => $voucher->main_ledger_id,
            'place_of_supply_state_id' => $voucher->place_of_supply_state_id,
            'reverse_charge' => $voucher->reverse_charge,
            'itc_eligible' => $voucher->itc_eligible,
            'salesman_id' => $voucher->salesman_id,
            'reason' => $voucher->voucher_type === VoucherType::StockJournal ? $voucher->reason : null,
            'payment_terms' => $voucher->payment_terms,
            'credit_days' => $voucher->credit_days,
            'payment_mode' => $voucher->payment_mode?->value,
            'note_type' => $voucher->note_type,
            'narration' => $voucher->narration,
            'billing_name' => $voucher->billing_name,
            'billing_mobile' => $voucher->billing_mobile,
            'billing_address' => $voucher->billing_address,
            'template' => $voucher->template,
            // Other charges on a bill that came from Tally have no product, so they are not copied to a new bill.
            'items' => $voucher->items->reject(fn (VoucherItem $i) => $i->isOtherCharge($voucher))->values()->map(fn (VoucherItem $i) => [
                'product_id' => $i->product_id,
                'ledger_id' => $i->ledger_id,
                'description' => $i->description,
                'qty' => $i->qty,
                'rate' => $i->rate,
                'discount_pct' => $i->discount_pct,
                'gst_rate' => $i->gst_rate,
                'hsn_sac' => $i->hsn_sac,
                'amount' => $voucher->hasLedgerLines() || $i->isPurchaseCharge($voucher) ? $i->taxable_amount : $i->line_total,
                'dr_cr' => $i->dr_cr,
                'narration' => $i->narration,
            ])->all(),
        ];
    }

    /**
     * Prefilled, unsaved bill made from challans or proformas of one party (module 26).
     *
     * @param  non-empty-list<Voucher>  $sources
     * @return array<string, mixed>
     */
    public function billPayload(array $sources): array
    {
        $first = $sources[0];
        $type = $first->voucher_type->billedAs();
        if ($type === null) {
            throw new DomainException('This voucher can not be turned into a bill.', 'VALIDATION_FAILED');
        }
        foreach ($sources as $s) {
            $this->assertBillable($s, $type, $first->party_ledger_id, null);
        }

        return array_merge($this->duplicatePayload($first), [
            'voucher_type' => $type->value,
            'source_voucher_ids' => array_map(fn (Voucher $s) => $s->id, $sources),
            'items' => array_merge(...array_map(fn (Voucher $s) => $this->duplicatePayload($s)['items'], $sources)),
        ]);
    }

    /** A billed challan or proforma is fixed: its invoice carries the goods and the amounts. */
    private function assertNotBilled(Voucher $voucher): void
    {
        if ($voucher->billed_in_id !== null) {
            throw new DomainException("{$voucher->voucher_number} is billed in {$this->billNumber($voucher)}. Cancel or delete that bill first.", 'VOUCHER_BILLED');
        }
    }

    private function billNumber(Voucher $source): string
    {
        return (string) Voucher::query()->whereKey($source->billed_in_id)->value('voucher_number');
    }

    private function assertBillable(Voucher $source, VoucherType $type, ?int $partyId, ?int $billId): void
    {
        $error = match (true) {
            $source->voucher_type->billedAs() !== $type => "{$source->voucher_number} can not be billed in this voucher.",
            $source->isCancelled() => "{$source->voucher_number} is cancelled.",
            $source->billed_in_id !== null && $source->billed_in_id !== $billId => "{$source->voucher_number} is already billed in {$this->billNumber($source)}.",
            $source->party_ledger_id !== $partyId => "{$source->voucher_number} is for another party.",
            default => null,
        };
        if ($error !== null) {
            throw new DomainException($error, 'VALIDATION_FAILED', ['source_voucher_ids' => [$error]]);
        }
    }

    /**
     * Links the challans and proformas billed in $bill. A linked challan hands its stock over to the bill;
     * one taken off the bill is open again and moves its own stock.
     *
     * @param  list<int>  $ids
     */
    private function setSources(Voucher $bill, array $ids): void
    {
        foreach ($bill->sources()->get() as $old) {
            if (in_array($old->id, $ids, true)) {
                continue;
            }
            $old->billed_in_id = null;
            $old->save();
            $old->load('items');
            $this->posting->postStock($old->setRelation('company', $bill->company));
        }
        if ($ids === []) {
            return;
        }
        $sources = Voucher::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        if ($sources->count() !== count($ids)) {
            throw new DomainException('A selected challan was not found.', 'VALIDATION_FAILED');
        }
        foreach ($sources as $source) {
            $this->assertBillable($source, $bill->voucher_type, $bill->party_ledger_id, $bill->id);
            if ($source->billed_in_id === null) {
                $this->posting->unpostStock($source);
                $source->billed_in_id = $bill->id;
                $source->save();
            }
        }
    }

    public function financialYearFor(Company $company, string $date): FinancialYear
    {
        $d = CarbonImmutable::parse($date)->toDateString();
        if ($d < $company->books_begin_date->toDateString()) {
            throw new DomainException('Date is before the books beginning date ('.$company->books_begin_date->format('d-m-Y').').', 'VALIDATION_FAILED');
        }
        $fy = FinancialYear::query()->where('start_date', '<=', $d)->where('end_date', '>=', $d)->first();
        if ($fy === null) {
            throw DomainException::fyNotFound(CarbonImmutable::parse($d)->format('d-m-Y'));
        }
        if ($fy->is_locked) {
            throw DomainException::fyLocked($fy->label);
        }
        $this->monthLocks->assertOpen($company->id, $d);

        return $fy;
    }

    /** Company-level default sales/purchase ledger (settings), if it still exists. */
    private function settingLedger(Company $company, string $key): ?int
    {
        $id = $company->setting($key);

        return $id && Ledger::query()->whereKey((int) $id)->exists() ? (int) $id : null;
    }

    private function fillAndPost(Company $company, Voucher $voucher, VoucherInput $in, ?User $user): void
    {
        [$lines, $totals, $interstate, $pos] = $this->compute($company, $in);
        $type = $in->type;
        $party = $in->partyLedgerId ? Ledger::query()->findOrFail($in->partyLedgerId) : null;

        $voucher->date = Carbon::parse($in->date);
        $voucher->party_ledger_id = $party?->id;
        $voucher->cash_bank_ledger_id = $in->cashBankLedgerId;
        // An edit that does not send the sales/purchase ledger (web form, older app) keeps the one it had.
        $voucher->main_ledger_id = $in->mainLedgerId ?? $voucher->main_ledger_id ?? match ($type->value) {
            'sales' => $this->settingLedger($company, 'default_sales_ledger_id'),
            'purchase' => $this->settingLedger($company, 'default_purchase_ledger_id'),
            default => null,
        };
        $voucher->reference_no = $in->referenceNo;
        $voucher->reference_date = $in->referenceDate !== null ? Carbon::parse($in->referenceDate) : null;
        $voucher->place_of_supply_state_id = $pos;
        $voucher->is_interstate = $interstate;
        $voucher->reverse_charge = $in->reverseCharge;
        $voucher->itc_eligible = $in->itcEligible || ! $type->hasLedgerLines();
        $voucher->salesman_id = $this->salesmanFor($voucher, $in);
        $voucher->payment_terms = $in->paymentTerms;
        $voucher->credit_days = $in->creditDays ?? $party?->credit_days;
        $voucher->due_date = $voucher->credit_days ? Carbon::parse($in->date)->addDays((int) $voucher->credit_days) : null;
        $voucher->original_voucher_id = $in->originalVoucherId;
        $voucher->note_type = $type === VoucherType::CreditNote || $type === VoucherType::DebitNote ? ($in->noteType ?? 'item') : null;
        $voucher->sales_channel = $in->salesChannel ?? $voucher->sales_channel;
        $voucher->moves_stock = $in->movesStock ?? $voucher->moves_stock ?? true;
        $voucher->reason = $in->reason;
        $voucher->payment_mode = $in->paymentMode !== null ? PaymentMode::tryFrom($in->paymentMode) : null;
        $voucher->cheque_no = $in->chequeNo;
        $voucher->cheque_date = $in->chequeDate !== null ? Carbon::parse($in->chequeDate) : null;
        $voucher->narration = $in->narration;
        $voucher->billing_name = $in->billingName ?? $party?->name;
        $voucher->billing_address = $in->billingAddress ?? $party?->address;
        // Marketplace sales are to the buyers of each state, so the marketplace's own GSTIN never goes on the bill.
        $voucher->billing_gstin = $voucher->sales_channel !== null ? null : $party?->gstin;
        $voucher->billing_mobile = $in->billingMobile ?? $party?->mobile;
        // Null = use the company's default design at print time (T-076); a value is an explicit per-invoice choice.
        $voucher->template = $type->hasItems() ? $in->template : null;
        $voucher->taxable_total = (string) $totals['taxable'];
        $voucher->cgst_total = (string) $totals['cgst'];
        $voucher->sgst_total = (string) $totals['sgst'];
        $voucher->igst_total = (string) $totals['igst'];
        $voucher->round_off = (string) $totals['round_off'];
        $voucher->grand_total = (string) $totals['grand_total'];
        $voucher->save();

        $voucher->items()->delete();
        foreach ($lines as $n => $line) {
            $row = array_map(fn ($v) => $v instanceof BigDecimal ? (string) $v : $v, $line);
            unset($row['unit_code'], $row['product_name']);
            $voucher->items()->create($row + ['line_no' => $n + 1]);
        }
        $voucher->unsetRelation('items');
        $voucher->setRelation('company', $company);
        $voucher->unsetRelation('party');

        if ($in->sourceIds !== null) {
            $this->setSources($voucher, $in->sourceIds);
        }
        $this->posting->post($voucher);
        if ($type === VoucherType::StockJournal) {
            $this->valueStockVoucher($voucher);
        }
    }

    /** The salesman sent, the one the voucher had, or for a credit note the one of the bill it is against. */
    private function salesmanFor(Voucher $voucher, VoucherInput $in): ?int
    {
        if (! $in->type->isSalesSide()) {
            return null;
        }
        if ($in->salesmanId !== null && Salesman::query()->whereKey($in->salesmanId)->doesntExist()) {
            throw new DomainException('Selected salesman was not found.', 'VALIDATION_FAILED');
        }
        $id = $in->salesmanGiven ? $in->salesmanId : $voucher->salesman_id;

        return $id ?? ($in->type === VoucherType::CreditNote && $in->originalVoucherId !== null
            ? Voucher::query()->whereKey($in->originalVoucherId)->value('salesman_id') : null);
    }

    /** Shows the FIFO cost of the goods on a stock voucher, as worked out when it is saved. */
    private function valueStockVoucher(Voucher $voucher): void
    {
        $moves = StockMovement::query()->where('voucher_id', $voucher->id)->get()->keyBy('voucher_item_id');
        foreach ($voucher->items as $item) {
            $move = $moves->get($item->id);
            if ($move !== null) {
                $item->update(['rate' => $move->rate, 'line_total' => $move->value]);
            }
        }
        $voucher->grand_total = Money::str(Money::sum($moves->pluck('value')->all()));
        $voucher->save();
    }

    /**
     * Validate references and compute item lines + totals.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, BigDecimal>, 2: bool, 3: int|null}
     */
    private function compute(Company $company, VoucherInput $in): array
    {
        $type = $in->type;
        if ($in->items === []) {
            throw new DomainException('Add at least one line.', 'VALIDATION_FAILED');
        }

        $party = $in->partyLedgerId ? Ledger::query()->find($in->partyLedgerId) : null;
        if ($in->partyLedgerId && $party === null) {
            throw new DomainException('Selected party was not found.', 'VALIDATION_FAILED');
        }
        if ($in->cashBankLedgerId) {
            $cb = Ledger::query()->with('group')->find($in->cashBankLedgerId);
            if ($cb === null || ! in_array($cb->group?->system_key, ['cash_in_hand', 'bank_accounts'], true)) {
                throw new DomainException('Choose a Cash or Bank ledger.', 'VALIDATION_FAILED');
            }
        }

        // The sales/purchase ledger must be one of this company's ledgers (security review, Dec 2026).
        if ($in->mainLedgerId !== null && ! Ledger::query()->whereKey($in->mainLedgerId)->exists()) {
            throw new DomainException('Selected sales or purchase ledger was not found.', 'VALIDATION_FAILED');
        }

        // Item vouchers (sales, purchase, CN, DN).
        if ($type->hasItems()) {
            $pos = $in->placeOfSupplyStateId ?? $party->state_id ?? $company->state_id;
            if ($in->originalVoucherId) {
                $orig = Voucher::query()->find($in->originalVoucherId);
                if ($orig === null) {
                    throw new DomainException('Original voucher not found.', 'VALIDATION_FAILED');
                }
                $pos = $in->placeOfSupplyStateId ?? $orig->place_of_supply_state_id;
            }
            if (! $type->isSalesSide()) {
                // Inter-state when supplier state differs from ours (module 09).
                $supplierState = $in->placeOfSupplyStateId ?? $party->state_id ?? $company->state_id;
                $interstate = $supplierState !== $company->state_id;
                $pos = $company->state_id;
                if ($in->placeOfSupplyStateId !== null) {
                    $interstate = $in->placeOfSupplyStateId !== $company->state_id;
                    $pos = $in->placeOfSupplyStateId;
                }
            } else {
                $interstate = (int) $pos !== (int) $company->state_id;
            }
            $interstate = $in->mirror !== null ? $in->mirror->interstate : $interstate;
            $taxable = $company->isGstRegistered() || ! $type->isSalesSide() || $in->mirror !== null;
            if (in_array($type->value, VoucherType::inputTaxValues(), true) && $in->mirror === null) {
                $this->checkDuplicateBill($in);
            }
            if ($type->hasLedgerLines() && $in->partyLedgerId === null && $in->cashBankLedgerId === null) {
                throw new DomainException('Choose the supplier, or the cash or bank ledger it was paid from.', 'VALIDATION_FAILED');
            }

            $lines = [];
            $results = [];
            $costGroups = $type->hasLedgerLines() ? $this->costGroups($type) : [];
            $financial = $type->hasLedgerLines() || (($type === VoucherType::CreditNote || $type === VoucherType::DebitNote) && $in->noteType === 'financial');
            $productIds = array_filter(array_map(fn (ItemInput $i) => $i->productId, $in->items));
            $products = Product::query()->with('unit')->whereIn('id', $productIds)->get()->keyBy('id');

            foreach ($in->items as $item) {
                $product = $item->productId ? $products->get($item->productId) : null;
                if ($financial) {
                    $ledger = $item->ledgerId !== null ? Ledger::query()->find($item->ledgerId) : null;
                    if ($ledger === null) {
                        throw new DomainException('Choose a ledger on each line.', 'VALIDATION_FAILED');
                    }
                    if ($type->hasLedgerLines()) {
                        if (! in_array($ledger->group_id, $costGroups, true)) {
                            throw new DomainException($ledger->name.($type === VoucherType::AssetPurchase ? ' is not under Fixed Assets.' : ' is not an expense ledger.'), 'VALIDATION_FAILED');
                        }
                        if (! Money::of($item->amount ?? '0')->isPositive()) {
                            throw new DomainException('Each line needs an amount more than zero.', 'VALIDATION_FAILED');
                        }
                        if (! self::isAllowedRate($item->gstRate ?? '0')) {
                            throw new DomainException("GST rate {$item->gstRate}% is not allowed.", 'VALIDATION_FAILED');
                        }
                    }
                    $gstRate = $taxable ? ($item->gstRate ?? '0') : '0';
                    $r = $this->gst->line(new LineInput('1', $item->amount ?? $item->rate, '0', $gstRate), $interstate);
                    $results[] = $r;
                    $lines[] = $this->lineRow($r, $item, null, '1', $gstRate);

                    continue;
                }
                if ($in->mirror !== null && $product === null && $item->ledgerId !== null) {
                    $lines[] = $this->chargeRow($item);

                    continue;
                }
                if ($type === VoucherType::Purchase && $item->productId === null && $item->ledgerId !== null) {
                    [$r, $line] = $this->purchaseCharge($item, $interstate);
                    $results[] = $r;
                    $lines[] = $line;

                    continue;
                }
                if ($product === null) {
                    throw new DomainException('Choose a product on each line.', 'VALIDATION_FAILED');
                }
                if (! Money::of($item->qty)->isPositive()) {
                    throw new DomainException("Quantity must be more than zero for {$product->name}.", 'VALIDATION_FAILED');
                }
                $gstRate = $taxable ? ($item->gstRate ?? (string) $product->gst_rate) : '0';
                if ($in->mirror === null && ! self::isAllowedRate($gstRate)) {
                    throw new DomainException("GST rate {$gstRate}% is not allowed.", 'VALIDATION_FAILED');
                }
                $r = $this->gst->line(new LineInput($item->qty, $item->rate, $item->discountPct, $gstRate, (bool) $product->rate_includes_tax && $type->isSalesSide() && $in->mirror === null), $interstate);
                if ($item->taxable !== null) {
                    $r = $this->gst->withTaxable($r, $item->taxable, $gstRate, $interstate);
                }
                $results[] = $r;
                $lines[] = $this->lineRow($r, $item, $product, $item->qty, $gstRate);
            }

            if ($in->originalVoucherId && ! $financial) {
                $this->checkReturnQty($in, $lines);
            }

            if ($in->mirror !== null) {
                [$lines, $totals] = $this->mirrored($lines, $in->mirror);

                return [$lines, $totals, $interstate, $pos ? (int) $pos : null];
            }

            $t = $this->gst->totals($results, (bool) $company->setting('round_off'));
            [$roundOff, $grand] = [$t->roundOff, $t->grandTotal];
            if ($in->roundOff !== null && Money::of($in->roundOff)->abs()->isLessThan(Money::of('1'))) {
                $roundOff = Money::round2($in->roundOff);
                $grand = $t->beforeRound->plus($roundOff)->toScale(2);
            }

            return [$lines, [
                'taxable' => $t->taxable, 'cgst' => $t->cgst, 'sgst' => $t->sgst, 'igst' => $t->igst,
                'round_off' => $roundOff, 'grand_total' => $grand,
            ], $interstate, $pos ? (int) $pos : null];
        }

        if ($type === VoucherType::StockJournal) {
            return $this->computeStock($in);
        }

        // Ledger vouchers (receipt, payment, journal).
        $lines = [];
        $dr = BigDecimal::zero();
        $cr = BigDecimal::zero();
        foreach ($in->items as $item) {
            $amount = Money::round2($item->amount ?? '0');
            if (! $amount->isPositive()) {
                throw new DomainException('Each line needs an amount more than zero.', 'VALIDATION_FAILED');
            }
            if ($item->ledgerId === null || Ledger::query()->whereKey($item->ledgerId)->doesntExist()) {
                throw new DomainException('Choose a ledger on each line.', 'VALIDATION_FAILED');
            }
            $side = $type === VoucherType::Journal ? DrCr::tryFrom((string) $item->drCr) : null;
            if ($type === VoucherType::Journal && $side === null) {
                throw new DomainException('Each journal line must be Dr or Cr.', 'VALIDATION_FAILED');
            }
            if ($side === DrCr::Dr) {
                $dr = $dr->plus($amount);
            } elseif ($side === DrCr::Cr) {
                $cr = $cr->plus($amount);
            }
            $lines[] = [
                'ledger_id' => $item->ledgerId,
                'product_id' => null,
                'description' => $item->description,
                'line_total' => $amount,
                'dr_cr' => $side?->value,
                'narration' => $item->narration,
                'allocations' => $item->allocations ?: null,
            ];
        }
        if ($type === VoucherType::Journal && ! $dr->isEqualTo($cr)) {
            throw DomainException::unbalanced(Money::format($dr), Money::format($cr));
        }
        if ($type !== VoucherType::Journal && $in->cashBankLedgerId === null) {
            throw new DomainException('Choose the Cash or Bank ledger.', 'VALIDATION_FAILED');
        }
        $total = $type === VoucherType::Journal ? $dr : Money::sum(array_map(fn ($l) => $l['line_total'], $lines));
        $zero = BigDecimal::zero()->toScale(2);

        return [$lines, [
            'taxable' => $zero, 'cgst' => $zero, 'sgst' => $zero, 'igst' => $zero, 'round_off' => $zero, 'grand_total' => $total->toScale(2),
        ], false, null];
    }

    /** Account groups a line of this voucher may post to. @return list<int> */
    private function costGroups(VoucherType $type): array
    {
        if ($type === VoucherType::AssetPurchase) {
            return AccountGroup::query()->where('system_key', 'fixed_assets')->firstOrFail()->descendantIds();
        }

        return AccountGroup::query()->where('nature', GroupNature::Expense->value)->pluck('id')->map(intval(...))->values()->all();
    }

    /**
     * Stock voucher: products in (Dr) or out (Cr) with a quantity; the cost is worked out by FIFO after posting.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, BigDecimal>, 2: bool, 3: int|null}
     */
    private function computeStock(VoucherInput $in): array
    {
        $products = Product::query()->whereIn('id', array_filter(array_map(fn (ItemInput $i) => $i->productId, $in->items)))->get()->keyBy('id');
        $lines = [];
        foreach ($in->items as $item) {
            $product = $item->productId ? $products->get($item->productId) : null;
            if ($product === null || ! $product->isGoods()) {
                throw new DomainException('Choose a product (goods) on each line.', 'VALIDATION_FAILED');
            }
            if (! Money::of($item->qty)->isPositive()) {
                throw new DomainException("Quantity must be more than zero for {$product->name}.", 'VALIDATION_FAILED');
            }
            $side = DrCr::tryFrom((string) $item->drCr) ?? throw new DomainException("Choose stock in or stock out for {$product->name}.", 'VALIDATION_FAILED');
            $rate = $side === DrCr::Dr ? Money::round4($item->rate) : BigDecimal::zero()->toScale(4);
            $lines[] = [
                'product_id' => $product->id, 'ledger_id' => null, 'description' => $item->description, 'hsn_sac' => $product->hsn_sac,
                'qty' => Money::round3($item->qty), 'unit_id' => $product->unit_id, 'rate' => $rate,
                'line_total' => Money::round2(Money::of($item->qty)->multipliedBy($rate)), 'dr_cr' => $side->value, 'narration' => $item->narration,
            ];
        }
        $zero = BigDecimal::zero()->toScale(2);

        return [$lines, [
            'taxable' => $zero, 'cgst' => $zero, 'sgst' => $zero, 'igst' => $zero, 'round_off' => $zero,
            'grand_total' => Money::sum(array_column($lines, 'line_total'))->toScale(2),
        ], false, null];
    }

    /** @return array<string, mixed> */
    private function lineRow(LineResult $r, ItemInput $item, ?Product $product, string $qty, string $gstRate): array
    {
        return [
            'product_id' => $product?->id,
            'ledger_id' => $product ? $item->postTo : $item->ledgerId,
            'description' => $item->description ?? $product->description ?? $product?->name,
            'hsn_sac' => $item->hsnSac ?? $product?->hsn_sac,
            'qty' => Money::round3($qty),
            'unit_id' => $product?->unit_id,
            'rate' => $r->rate,
            'discount_pct' => Money::round2($item->discountPct),
            'discount_amount' => $r->discountAmount,
            'taxable_amount' => $r->taxable,
            'gst_rate' => Money::round2($gstRate),
            'cgst_amount' => $r->cgst,
            'sgst_amount' => $r->sgst,
            'igst_amount' => $r->igst,
            'line_total' => $r->total,
            'narration' => $item->narration,
        ];
    }

    /**
     * Loading, freight and the like on a purchase bill (T-273): an expense ledger with an amount before GST.
     *
     * @return array{0: LineResult, 1: array<string, mixed>}
     */
    private function purchaseCharge(ItemInput $item, bool $interstate): array
    {
        $ledger = Ledger::query()->find($item->ledgerId);
        if ($ledger === null) {
            throw new DomainException('Choose a ledger for each charge.', 'VALIDATION_FAILED');
        }
        if (! in_array($ledger->group_id, $this->costGroups(VoucherType::GstExpense), true)) {
            throw new DomainException($ledger->name.' is not an expense ledger.', 'VALIDATION_FAILED');
        }
        $rate = $item->gstRate ?? '0';
        if (! self::isAllowedRate($rate)) {
            throw new DomainException("GST rate {$rate}% is not allowed.", 'VALIDATION_FAILED');
        }
        $qty = $item->amount !== null ? '1' : $item->qty;
        $r = $this->gst->line(new LineInput($qty, $item->amount ?? $item->rate, $item->amount !== null ? '0' : $item->discountPct, $rate), $interstate);
        if (! $r->taxable->isPositive()) {
            throw new DomainException("The amount of {$ledger->name} must be more than zero.", 'VALIDATION_FAILED');
        }
        $line = $this->lineRow($r, $item, null, $qty, $rate);
        if ($item->amount !== null) {
            $line['discount_pct'] = BigDecimal::zero()->toScale(2);
        }

        return [$r, $line];
    }

    /** A charge after tax (freight, TDS, cess) on a bill from Tally: a ledger and an amount, no taxable value. @return array<string, mixed> */
    private function chargeRow(ItemInput $item): array
    {
        if (Ledger::query()->whereKey($item->ledgerId)->doesntExist()) {
            throw new DomainException('Choose a ledger on each line.', 'VALIDATION_FAILED');
        }
        $zero = BigDecimal::zero()->toScale(2);

        return [
            'product_id' => null, 'ledger_id' => $item->ledgerId, 'description' => $item->description, 'hsn_sac' => null,
            'qty' => BigDecimal::zero()->toScale(3), 'unit_id' => null, 'rate' => BigDecimal::zero()->toScale(4),
            'discount_pct' => $zero, 'discount_amount' => $zero, 'taxable_amount' => $zero, 'gst_rate' => $zero,
            'cgst_amount' => $zero, 'sgst_amount' => $zero, 'igst_amount' => $zero,
            'line_total' => Money::round2($item->amount), 'narration' => $item->narration,
        ];
    }

    /**
     * Totals exactly as the other program booked them. A difference in tax (it may round the bill, not each line)
     * goes on the largest taxed line, so the lines still add up to the totals.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: array<string, BigDecimal>}
     */
    private function mirrored(array $lines, MirrorFigures $mirror): array
    {
        $largest = null;
        foreach ($lines as $n => $line) {
            if ($line['taxable_amount']->isZero()) {
                continue;
            }
            $best = $largest === null ? null : $lines[$largest];
            $better = $best === null
                || ($best['gst_rate']->isZero() && ! $line['gst_rate']->isZero())
                || ($best['gst_rate']->isZero() === $line['gst_rate']->isZero() && $line['taxable_amount']->abs()->isGreaterThan($best['taxable_amount']->abs()));
            if ($better) {
                $largest = $n;
            }
        }
        foreach (['cgst' => $mirror->cgst, 'sgst' => $mirror->sgst, 'igst' => $mirror->igst] as $head => $booked) {
            $diff = Money::round2($booked)->minus(Money::sum(array_column($lines, $head.'_amount')));
            if ($diff->isZero()) {
                continue;
            }
            if ($largest === null) {
                throw new DomainException('The bill has GST but no taxable line.', 'VALIDATION_FAILED');
            }
            $lines[$largest][$head.'_amount'] = $lines[$largest][$head.'_amount']->plus($diff);
            $lines[$largest]['line_total'] = $lines[$largest]['line_total']->plus($diff);
        }
        $roundOff = Money::round2($mirror->roundOff);

        return [$lines, [
            'taxable' => Money::sum(array_column($lines, 'taxable_amount'))->toScale(2),
            'cgst' => Money::round2($mirror->cgst), 'sgst' => Money::round2($mirror->sgst), 'igst' => Money::round2($mirror->igst),
            'round_off' => $roundOff,
            'grand_total' => Money::sum(array_column($lines, 'line_total'))->plus($roundOff)->toScale(2),
        ]];
    }

    private function checkDuplicateBill(VoucherInput $in): void
    {
        if ($in->referenceNo === null || $in->partyLedgerId === null) {
            return;
        }
        $fy = FinancialYear::query()->where('start_date', '<=', $in->date)->where('end_date', '>=', $in->date)->first();
        $dup = Voucher::query()->whereIn('voucher_type', VoucherType::inputTaxValues())->posted()
            ->where('party_ledger_id', $in->partyLedgerId)
            ->where('reference_no', $in->referenceNo)
            ->when($fy, fn ($q) => $q->where('financial_year_id', $fy->id))
            ->when($this->editingId, fn ($q) => $q->whereKeyNot($this->editingId))
            ->exists();
        if ($dup) {
            throw new DomainException("Supplier bill {$in->referenceNo} is already entered for this supplier.", 'DUPLICATE_BILL');
        }
    }

    private ?int $editingId = null;

    /** @param list<array<string, mixed>> $lines */
    private function checkReturnQty(VoucherInput $in, array $lines): void
    {
        $orig = Voucher::query()->with('items')->findOrFail($in->originalVoucherId);
        $sold = [];
        foreach ($orig->items as $i) {
            if ($i->product_id) {
                $sold[$i->product_id] = ($sold[$i->product_id] ?? BigDecimal::zero())->plus(Money::of($i->qty));
            }
        }
        $returned = VoucherItem::query()
            ->whereHas('voucher', fn ($q) => $q->where('original_voucher_id', $orig->id)->posted()->when($this->editingId, fn ($q2) => $q2->whereKeyNot($this->editingId)))
            ->selectRaw('product_id, SUM(qty) as q')->groupBy('product_id')->pluck('q', 'product_id');
        $now = [];
        foreach ($lines as $l) {
            $pid = $l['product_id'];
            $now[$pid] = ($now[$pid] ?? BigDecimal::zero())->plus(Money::of($l['qty']));
        }
        foreach ($now as $pid => $qty) {
            $allowed = ($sold[$pid] ?? BigDecimal::zero())->minus(Money::of((string) ($returned[$pid] ?? '0')));
            if ($qty->isGreaterThan($allowed)) {
                throw new DomainException('Return quantity is more than the original quantity left to return ('.Money::round3($allowed).').', 'RETURN_QTY_EXCEEDED');
            }
        }
    }

    /** A rate of the company's GST tax masters (T-246). An inactive one still works on old bills and products. */
    public static function isAllowedRate(string $rate): bool
    {
        return GstRate::query()->where('rate', Money::str($rate))->exists() && Money::of($rate)->isEqualTo(Money::str($rate));
    }
}
