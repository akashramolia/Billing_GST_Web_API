<?php

declare(strict_types=1);

use App\Domain\Accounting\PostingEngine;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Enums\SystemLedger;
use App\Enums\VoucherType as T;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\FinancialYear;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\StockMovement;
use App\Models\VoucherSeries;
use App\Support\Money;

beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->cust = $this->party('Cust GJ');
    $this->custMh = $this->party('Cust MH', 'customer', '27');
    $this->sup = $this->party('Supplier', 'supplier');
    $this->widget = $this->product('Widget', '18', '10', '50');
});

function balances(): array
{
    return LedgerEntry::query()->with('ledger')->get()->groupBy(fn ($e) => $e->ledger->name)
        ->map(fn ($rows) => (string) Money::sum($rows->pluck('debit'))->minus(Money::sum($rows->pluck('credit'))))->all();
}

it('provisions a company with groups, system ledgers, FY and series', function () {
    expect(AccountGroup::count())->toBe(21)
        ->and(Ledger::query()->whereNotNull('system_key')->count())->toBe(count(SystemLedger::cases()))
        ->and(FinancialYear::first()->label)->toBe('2026-27')
        ->and(VoucherSeries::count())->toBe(13)
        ->and(VoucherSeries::query()->where('voucher_type', 'sales')->first()->preview())->toBe('INV/26-27/0001');
});

it('posts an intra-state sale with exact GST entries and stock', function () {
    $v = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '100']]], $this->user);

    expect($v->voucher_number)->toBe('INV/26-27/0001')
        ->and($v->taxable_total)->toBe('1000.00')->and($v->cgst_total)->toBe('90.00')->and($v->sgst_total)->toBe('90.00')
        ->and($v->grand_total)->toBe('1180.00');
    $b = balances();
    expect($b['Cust GJ'])->toBe('1180.00')->and($b['Sales'])->toBe('-1000.00')
        ->and($b['Output CGST'])->toBe('-90.00')->and($b['Output SGST'])->toBe('-90.00');
    expect((string) app(FifoStockService::class)->qtyOnHand($this->widget))->toBe('0.000');
});

it('uses IGST for inter-state and posts round off', function () {
    $v = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->custMh->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '99.50']]]);
    expect($v->is_interstate)->toBeTrue()->and($v->igst_total)->toBe('17.91')->and($v->round_off)->toBe('-0.41')->and($v->grand_total)->toBe('117.00');
    expect(balances()['Round Off'])->toBe('0.41');
});

it('values cost of sales by FIFO', function () {
    $this->voucher(T::Purchase, ['date' => '2026-12-10', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-1', 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '60']]]);
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '15', 'rate' => '100']]]);
    expect(StockMovement::query()->where('voucher_id', $sale->id)->value('value'))->toBe('800.00')
        ->and((string) app(FifoStockService::class)->closingValue('2026-12-31'))->toBe('300.00');
});

it('rebuilds FIFO when a back-dated purchase is entered', function () {
    $this->voucher(T::Purchase, ['date' => '2026-12-10', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-1', 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '60']]]);
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '15', 'rate' => '100']]]);
    $this->voucher(T::Purchase, ['date' => '2026-05-01', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-0', 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '40']]]);
    // Now layers: 10@50 (opening), 10@40 (May), 10@60 (Dec). Sale of 15 = 500 + 200.
    expect(StockMovement::query()->where('voucher_id', $sale->id)->value('value'))->toBe('700.00');
});

it('blocks negative stock by default and allows it when the setting is on', function () {
    $data = ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '11', 'rate' => '100']]];
    expect(fn () => $this->voucher(T::Sales, $data))->toThrow(DomainException::class, 'Insufficient stock');
    $this->company->update(['settings' => array_merge($this->company->settings, ['allow_negative_stock' => true])]);
    expect($this->voucher(T::Sales, $data)->grand_total)->toBe('1298.00');
});

it('rejects duplicate supplier bills', function () {
    $data = ['date' => '2026-12-10', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-1', 'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '60']]];
    $this->voucher(T::Purchase, $data);
    expect(fn () => $this->voucher(T::Purchase, $data))->toThrow(DomainException::class, 'already entered');
});

it('tracks bill-wise outstanding through receipts and credit notes', function () {
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '100']]]);
    $bill = BillReference::query()->where('voucher_id', $sale->id)->firstOrFail();
    $this->voucher(T::Receipt, ['date' => '2026-12-16', 'cash_bank_ledger_id' => Ledger::system(SystemLedger::Cash)->id, 'payment_mode' => 'cash',
        'items' => [['ledger_id' => $this->cust->id, 'amount' => '1000', 'allocations' => [['type' => 'against', 'bill_reference_id' => $bill->id, 'amount' => '1000']]]]]);
    expect((string) app(PostingEngine::class)->outstanding($bill))->toBe('180.00');

    $cn = $this->voucher(T::CreditNote, ['date' => '2026-12-17', 'party_ledger_id' => $this->cust->id, 'original_voucher_id' => $sale->id, 'reason' => 'Sales return',
        'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '100']]]);
    expect($cn->grand_total)->toBe('118.00')
        ->and((string) app(PostingEngine::class)->outstanding($bill))->toBe('62.00')
        ->and((string) app(FifoStockService::class)->qtyOnHand($this->widget))->toBe('1.000');
    $b = balances();
    expect($b['Sales Return'])->toBe('100.00')->and($b['Cust GJ'])->toBe('62.00');
});

it('rejects returning more than was sold', function () {
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '2', 'rate' => '100']]]);
    expect(fn () => $this->voucher(T::CreditNote, ['date' => '2026-12-17', 'party_ledger_id' => $this->cust->id, 'original_voucher_id' => $sale->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '3', 'rate' => '100']]]))
        ->toThrow(DomainException::class, 'Return quantity');
});

it('rejects an unbalanced journal', function () {
    expect(fn () => $this->voucher(T::Journal, ['date' => '2026-12-17', 'items' => [
        ['ledger_id' => $this->cust->id, 'dr_cr' => 'dr', 'amount' => '10'],
        ['ledger_id' => $this->sup->id, 'dr_cr' => 'cr', 'amount' => '9'],
    ]]))->toThrow(DomainException::class, 'do not match');
});

it('edits by replacing postings without duplicates', function () {
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '5', 'rate' => '100']]], $this->user);
    $count = $sale->entries()->count();
    $svc = app(VoucherService::class);
    $edited = $svc->update($this->company, $sale->fresh(), VoucherInput::fromArray(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '4', 'rate' => '100']]]), $this->user);
    expect($edited->entries()->count())->toBe($count)->and($edited->grand_total)->toBe('472.00')->and($edited->voucher_number)->toBe('INV/26-27/0001')
        ->and((string) app(FifoStockService::class)->qtyOnHand($this->widget))->toBe('6.000')
        ->and($edited->history()->pluck('event')->all())->toBe(['updated', 'created']);
});

it('cancels: removes effect, keeps the number', function () {
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '5', 'rate' => '100']]]);
    app(VoucherService::class)->cancel($sale->fresh(), 'Wrong party', $this->user);
    expect($sale->entries()->count())->toBe(0)
        ->and((string) app(FifoStockService::class)->qtyOnHand($this->widget))->toBe('10.000');
    $next = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '100']]]);
    expect($next->voucher_number)->toBe('INV/26-27/0002');
});

it('is idempotent on client_uuid', function () {
    $data = ['client_uuid' => '11111111-1111-4111-8111-111111111111', 'date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '1']]];
    expect($this->voucher(T::Sales, $data)->id)->toBe($this->voucher(T::Sales, $data)->id);
});

it('blocks vouchers in a locked financial year', function () {
    FinancialYear::query()->update(['is_locked' => true]);
    expect(fn () => $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '1']]]))
        ->toThrow(DomainException::class, 'locked');
});

it('keeps the trial balance balanced across all voucher types', function () {
    $cash = Ledger::system(SystemLedger::Cash)->id;
    $this->voucher(T::Purchase, ['date' => '2026-12-01', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'P1', 'items' => [['product_id' => $this->widget->id, 'qty' => '7', 'rate' => '33.33', 'discount_pct' => '2.5']]]);
    $this->voucher(T::Sales, ['date' => '2026-12-02', 'party_ledger_id' => $this->custMh->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '3', 'rate' => '77.77', 'gst_rate' => '28']]]);
    $this->voucher(T::Payment, ['date' => '2026-12-03', 'cash_bank_ledger_id' => $cash, 'payment_mode' => 'cash', 'items' => [['ledger_id' => $this->sup->id, 'amount' => '50.55']]]);
    $this->voucher(T::Receipt, ['date' => '2026-12-04', 'cash_bank_ledger_id' => $cash, 'payment_mode' => 'cash', 'items' => [['ledger_id' => $this->custMh->id, 'amount' => '20']]]);
    $this->voucher(T::DebitNote, ['date' => '2026-12-05', 'party_ledger_id' => $this->sup->id, 'note_type' => 'financial', 'items' => [['ledger_id' => Ledger::system(SystemLedger::PurchaseReturn)->id, 'amount' => '10', 'gst_rate' => '18']]]);
    expect((string) Money::sum(LedgerEntry::query()->pluck('debit')))->toBe((string) Money::sum(LedgerEntry::query()->pluck('credit')));
});
