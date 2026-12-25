<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Domain\Reports\ReportRegistry;
use App\Enums\VoucherType;
use App\Filament\App\Resources\GstExpenses\Pages\CreateGstExpense;
use App\Filament\App\Resources\GstExpenses\Pages\EditGstExpense;
use App\Filament\App\Resources\SalesInvoices\Pages\CreateSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\EditSalesInvoice;
use App\Filament\App\Resources\StockVouchers\Pages\CreateStockVoucher;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\Salesman;
use App\Models\StockMovement;
use App\Models\Voucher;
use App\Pdf\VoucherPdf;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->service = app(VoucherService::class);
    $this->qty = fn ($product, ?string $date = null): string => (string) app(FifoStockService::class)->qtyOnHand($product, $date);
    $this->entries = fn (Voucher $v): array => LedgerEntry::query()->with('ledger')->where('voucher_id', $v->id)->orderBy('line_no')->get()
        ->map(fn ($e) => [$e->ledger->name, $e->debit, $e->credit])->all();
    $this->ledger = fn (string $name, string $group): Ledger => Ledger::query()->create(['name' => $name, 'group_id' => AccountGroup::idForKey($group)]);
    $this->report = fn (string $key, array $f = []): array => app(ReportRegistry::class)->make($key)->run($f + ['from' => '2026-04-01', 'to' => '2027-03-31']);
});

it('moves stock on a delivery challan without touching the accounts, and lets the bill take the goods over', function () {
    $widget = $this->product(openingQty: '10', openingRate: '40');
    $client = $this->party('Ravi');
    $challan = fn (string $date, string $qty) => $this->voucher(VoucherType::DeliveryChallan, [
        'date' => $date, 'party_ledger_id' => $client->id, 'items' => [['product_id' => $widget->id, 'qty' => $qty, 'rate' => '100']],
    ]);
    $a = $challan('2026-05-01', '2');
    $b = $challan('2026-05-10', '3');

    expect($a->voucher_number)->toBe('DC/26-27/0001')->and((string) $a->grand_total)->toBe('236.00')
        ->and(LedgerEntry::query()->count())->toBe(0)
        ->and(($this->qty)($widget))->toBe('5.000')
        ->and(($this->report)('day-book')[0])->toBe([]);

    $payload = $this->service->billPayload([$a, $b]);
    expect($payload['voucher_type'])->toBe('sales')->and($payload['items'])->toHaveCount(2);
    $payload['date'] = '2026-06-01';
    $payload['items'][1]['qty'] = '4';
    $bill = $this->voucher(VoucherType::Sales, $payload);

    // Goods of the challans left on the challan dates, the one extra piece on the bill's date.
    expect(($this->qty)($widget))->toBe('4.000')
        ->and(($this->qty)($widget, '2026-05-31'))->toBe('5.000')
        ->and(StockMovement::query()->where('voucher_id', $a->id)->count())->toBe(0)
        ->and($a->refresh()->billed_in_id)->toBe($bill->id);

    // A billed challan is fixed, and can't be billed twice.
    foreach ([fn () => $this->service->cancel($a, 'x', null), fn () => $this->service->delete($a, null), fn () => $this->voucher(VoucherType::Sales, $payload)] as $refused) {
        expect($refused)->toThrow(DomainException::class);
    }

    // An edit that says nothing about challans keeps them; cancelling the bill opens them again.
    $edit = $this->service->duplicatePayload($bill);
    $bill = $this->service->update($this->company, $bill, VoucherInput::fromArray(VoucherType::Sales, ['date' => '2026-06-01'] + $edit), null);
    expect($bill->sources()->count())->toBe(2)->and(($this->qty)($widget, '2026-05-31'))->toBe('5.000');
    $this->service->cancel($bill, 'Wrong bill', null);
    expect($a->refresh()->billed_in_id)->toBeNull()->and(($this->qty)($widget))->toBe('5.000')
        ->and(StockMovement::query()->where('voucher_id', $b->id)->count())->toBe(1);
});

it('keeps goods sold before the supplier bill arrived in stock from the purchase challan date', function () {
    $widget = $this->product();
    $supplier = $this->party('Mehta', 'supplier');
    $challan = $this->voucher(VoucherType::PurchaseChallan, [
        'date' => '2026-05-01', 'party_ledger_id' => $supplier->id, 'reference_no' => 'CH-9', 'items' => [['product_id' => $widget->id, 'qty' => '5', 'rate' => '40']],
    ]);
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-05', 'party_ledger_id' => $this->party('Ravi')->id, 'items' => [['product_id' => $widget->id, 'qty' => '5', 'rate' => '100']]]);

    // The bill says 42, so the goods cost 42.
    $payload = $this->service->billPayload([$challan]);
    $payload['items'][0]['rate'] = '42';
    $bill = $this->voucher(VoucherType::Purchase, ['date' => '2026-05-20', 'reference_no' => 'B-1'] + $payload);
    $move = StockMovement::query()->where('voucher_id', $bill->id)->sole();
    expect($move->date->toDateString())->toBe('2026-05-01')->and((string) $move->value)->toBe('210.00')
        ->and((string) StockMovement::query()->where('direction', 'out')->sole()->value)->toBe('210.00');

    $this->service->delete($bill, null);
    expect($challan->refresh()->billed_in_id)->toBeNull()->and(($this->qty)($widget))->toBe('0.000');
});

it('makes a proforma without stock or accounts and refuses another party', function () {
    $widget = $this->product(openingQty: '1', openingRate: '40');
    $ravi = $this->party('Ravi');
    $proforma = $this->voucher(VoucherType::Proforma, ['date' => '2026-05-01', 'party_ledger_id' => $ravi->id, 'items' => [['product_id' => $widget->id, 'qty' => '50', 'rate' => '100']]]);
    expect(($this->qty)($widget))->toBe('1.000')->and(LedgerEntry::query()->count())->toBe(0);

    $other = ['party_ledger_id' => $this->party('Someone else')->id, 'items' => [['product_id' => $widget->id, 'qty' => '1', 'rate' => '100']]];
    expect(fn () => $this->voucher(VoucherType::Sales, $other + $this->service->billPayload([$proforma])))->toThrow(DomainException::class, 'another party');
    $bill = $this->voucher(VoucherType::Sales, ['items' => $other['items']] + $this->service->billPayload([$proforma]));
    expect($proforma->refresh()->billed_in_id)->toBe($bill->id)->and(($this->qty)($widget))->toBe('0.000');
});

it('takes stock in and out with a stock voucher at FIFO cost', function () {
    $flour = $this->product('Flour', '5', '10', '30');
    $bread = $this->product('Bread', '0');
    $v = $this->voucher(VoucherType::StockJournal, ['date' => '2026-05-01', 'reason' => 'Production', 'items' => [
        ['product_id' => $flour->id, 'qty' => '4', 'direction' => 'out'],
        ['product_id' => $bread->id, 'qty' => '12', 'rate' => '10', 'direction' => 'in'],
    ]]);
    expect(($this->qty)($flour))->toBe('6.000')->and(($this->qty)($bread))->toBe('12.000')
        ->and($v->items->map(fn ($i) => (string) $i->line_total)->all())->toBe(['120.00', '120.00'])
        ->and(LedgerEntry::query()->count())->toBe(0);
    expect(fn () => $this->voucher(VoucherType::StockJournal, ['date' => '2026-05-01', 'reason' => 'Damaged', 'items' => [['product_id' => $flour->id, 'qty' => '7', 'direction' => 'out']]]))
        ->toThrow(DomainException::class);
    $this->service->delete($v, null);
    expect(($this->qty)($flour))->toBe('10.000');
});

it('books a GST expense with input tax, or the tax as cost when it can not be claimed', function () {
    $rent = ($this->ledger)('Office rent', 'indirect_expenses');
    $supplier = $this->party('Landlord', 'supplier');
    $data = ['date' => '2026-05-01', 'party_ledger_id' => $supplier->id, 'reference_no' => 'R-1', 'items' => [['ledger_id' => $rent->id, 'amount' => '1000', 'gst_rate' => '18', 'hsn_sac' => '997212']]];
    $v = $this->voucher(VoucherType::GstExpense, $data);
    expect(($this->entries)($v))->toBe([['Office rent', '1000.00', '0.00'], ['Input CGST', '90.00', '0.00'], ['Input SGST', '90.00', '0.00'], ['Landlord', '0.00', '1180.00']])
        ->and((string) BillReference::query()->where('voucher_id', $v->id)->sole()->amount)->toBe('1180.00');
    // Same supplier bill again, in any purchase-side voucher.
    expect(fn () => $this->voucher(VoucherType::GstExpense, $data))->toThrow(DomainException::class, 'already entered');

    $cash = Ledger::query()->where('system_key', 'cash')->sole();
    $blocked = $this->voucher(VoucherType::GstExpense, ['date' => '2026-05-02', 'cash_bank_ledger_id' => $cash->id, 'itc_eligible' => false, 'items' => [['ledger_id' => $rent->id, 'amount' => '100', 'gst_rate' => '5']]]);
    expect(($this->entries)($blocked))->toBe([['Office rent', '105.00', '0.00'], ['Cash', '0.00', '105.00']]);

    [$rows, $totals] = ($this->report)('gst-itc-register');
    expect($rows)->toHaveCount(1)->and($totals['totals']['total_gst'])->toBe('180.00');
    expect(($this->report)('gst-rate-wise', ['side' => 'input'])[1]['totals']['total_gst'])->toBe('180.00');

    // Saving it again from the edit form keeps the amount before GST.
    $again = $this->service->update($this->company, $v, VoucherInput::fromArray(VoucherType::GstExpense, ['date' => '2026-05-01', 'reference_no' => 'R-1'] + $this->service->duplicatePayload($v)), null);
    expect((string) $again->grand_total)->toBe('1180.00');
});

it('books a fixed asset and refuses a ledger outside Fixed Assets', function () {
    $laptop = ($this->ledger)('Laptop', 'fixed_assets');
    $rent = ($this->ledger)('Office rent', 'indirect_expenses');
    $data = fn (Ledger $l) => ['date' => '2026-05-01', 'party_ledger_id' => $this->party('Dell '.uniqid(), 'supplier', '27')->id, 'reference_no' => 'D-1', 'items' => [['ledger_id' => $l->id, 'amount' => '50000', 'gst_rate' => '18']]];
    expect(($this->entries)($this->voucher(VoucherType::AssetPurchase, $data($laptop)))[1])->toBe(['Input IGST', '9000.00', '0.00']);
    expect(fn () => $this->voucher(VoucherType::AssetPurchase, $data($rent)))->toThrow(DomainException::class, 'not under Fixed Assets');
    expect(fn () => $this->voucher(VoucherType::GstExpense, $data($laptop)))->toThrow(DomainException::class, 'not an expense ledger');
});

it('totals sales by salesman, less the returns of their bills', function () {
    $widget = $this->product(openingQty: '10', openingRate: '40');
    $client = $this->party('Ravi');
    $asha = Salesman::query()->create(['name' => 'Asha']);
    $line = fn (string $qty) => ['items' => [['product_id' => $widget->id, 'qty' => $qty, 'rate' => '100']], 'party_ledger_id' => $client->id];
    $bill = $this->voucher(VoucherType::Sales, ['date' => '2026-05-01', 'salesman_id' => $asha->id] + $line('3'));
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-01'] + $line('1'));
    $this->voucher(VoucherType::CreditNote, ['date' => '2026-05-02', 'original_voucher_id' => $bill->id, 'reason' => 'Return'] + $line('1'));

    [$rows] = ($this->report)('sales-register-salesman');
    expect(array_column($rows, 'taxable', 'name'))->toBe(['Asha' => '200.00', 'No salesman' => '100.00']);

    // An older app that does not send the salesman keeps the one on the bill.
    $bill = $this->service->update($this->company, $bill, VoucherInput::fromArray(VoucherType::Sales, ['date' => '2026-05-01'] + $line('3')), null);
    expect($bill->salesman_id)->toBe($asha->id);
});

it('serves the new documents and salesmen through the API, for the owner only', function () {
    $widget = $this->product(openingQty: '10', openingRate: '40');
    $client = $this->party('Ravi');
    $expense = ($this->ledger)('Freight', 'direct_expenses');
    $base = '/api/v1/companies/'.$this->company->id;
    Sanctum::actingAs($this->user);

    $id = $this->postJson($base.'/salesmen', ['name' => 'Asha', 'mobile' => '9800000000'])->assertCreated()->json('data.id');
    $this->postJson($base.'/salesmen', ['name' => 'Asha'])->assertStatus(422);
    $challan = $this->postJson($base.'/delivery-challans', ['date' => '2026-05-01', 'party_ledger_id' => $client->id, 'salesman_id' => $id, 'items' => [['product_id' => $widget->id, 'qty' => '2', 'rate' => '100']]])
        ->assertCreated()->assertJsonPath('data.salesman.name', 'Asha')->json('data.id');
    $payload = $this->postJson($base.'/vouchers/bill-payload', ['voucher_ids' => [$challan]])->assertOk()->json('data');
    $this->postJson($base.'/sales-invoices', $payload + [])->assertCreated()->assertJsonPath('data.sources.0.id', $challan)->assertJsonPath('data.salesman_id', $id);
    $this->getJson($base."/delivery-challans/{$challan}")->assertJsonPath('data.billed_in.voucher_type', 'sales');
    $this->getJson($base.'/delivery-challans?open=1')->assertJsonCount(0, 'data');
    $this->deleteJson($base."/salesmen/{$id}")->assertStatus(422);
    $this->putJson($base."/salesmen/{$id}", ['name' => 'Asha P', 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

    $stock = $this->postJson($base.'/stock-vouchers', ['date' => '2026-05-01', 'reason' => 'Damaged', 'items' => [['product_id' => $widget->id, 'qty' => '1', 'direction' => 'out']]])
        ->assertCreated()->assertJsonPath('data.items.0.direction', 'out')->assertJsonPath('data.grand_total', '40.00')->json('data.id');
    $exp = $this->postJson($base.'/gst-expenses', ['date' => '2026-05-01', 'party_ledger_id' => $this->party('Mover', 'supplier')->id, 'items' => [['ledger_id' => $expense->id, 'amount' => '100', 'gst_rate' => '5']]])->assertCreated()->json('data.id');

    $paths = ["/delivery-challans/{$challan}", "/stock-vouchers/{$stock}", "/gst-expenses/{$exp}"];
    foreach ($paths as $path) {
        expect($this->get($base.$path.'/pdf')->assertOk()->getContent())->toStartWith('%PDF');
    }

    $stranger = $this->makeUser();
    $theirs = $this->makeCompany($stranger);
    Sanctum::actingAs($stranger);
    $own = '/api/v1/companies/'.$theirs->id;
    foreach ($paths as $path) {
        $this->getJson($base.$path)->assertNotFound();
        $this->getJson($own.$path)->assertNotFound();
    }
    $this->putJson($own."/salesmen/{$id}", ['name' => 'X'])->assertNotFound();
    $this->deleteJson($own."/salesmen/{$id}")->assertNotFound();
    $this->getJson($own.'/salesmen')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($own.'/vouchers/bill-payload', ['voucher_ids' => [$challan]])->assertNotFound();
});

it('titles the PDF of each new document', function (string $type, string $title) {
    $widget = $this->product(openingQty: '10', openingRate: '40');
    $v = $this->voucher(VoucherType::from($type), ['date' => '2026-05-01', 'reason' => 'Damaged',
        'party_ledger_id' => $type === 'stock_journal' ? null : $this->party('P', VoucherType::from($type)->isSalesSide() ? 'customer' : 'supplier')->id,
        'items' => [['product_id' => $widget->id, 'qty' => '1', 'rate' => '10', 'direction' => 'out']]]);
    expect(app(VoucherPdf::class)->viewData($this->company, $v)['title'])->toBe($title)
        ->and(app(VoucherPdf::class)->render($this->company, $v)->output())->toStartWith('%PDF');
})->with([['delivery_challan', 'DELIVERY CHALLAN'], ['proforma', 'PROFORMA INVOICE'], ['purchase_challan', 'PURCHASE CHALLAN'], ['stock_journal', 'STOCK VOUCHER']]);

it('bills a challan and saves an expense and a stock voucher from the web forms', function () {
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs($this->user);
    Filament::setTenant($this->company);
    $widget = $this->product(openingQty: '10', openingRate: '40');
    $client = $this->party('Ravi');
    $rent = ($this->ledger)('Office rent', 'indirect_expenses');
    $challan = $this->voucher(VoucherType::DeliveryChallan, ['date' => '2026-05-01', 'party_ledger_id' => $client->id, 'items' => [['product_id' => $widget->id, 'qty' => '2', 'rate' => '100']]]);

    // Picking the challan in a new bill brings its items in; dropping it takes them out again.
    $form = Livewire::test(CreateSalesInvoice::class)->fillForm(['date' => '2026-05-02', 'party_ledger_id' => $client->id])
        ->set('data.source_voucher_ids', [$challan->id]);
    expect(array_column($form->get('data.items'), 'product_id'))->toBe([$widget->id]);
    $form->set('data.source_voucher_ids', []);
    expect($form->get('data.items'))->toBe([]);

    Livewire::withQueryParams(['bill' => $challan->id])->test(CreateSalesInvoice::class)->fillForm(['date' => '2026-05-02'])->call('create')->assertHasNoFormErrors();
    $bill = Voucher::query()->ofType(VoucherType::Sales)->sole();
    expect($challan->refresh()->billed_in_id)->toBe($bill->id)->and((string) $bill->grand_total)->toBe('236.00');
    Livewire::test(EditSalesInvoice::class, ['record' => $bill->id])->fillForm(['narration' => 'x'])->call('save')->assertHasNoFormErrors();
    expect($challan->refresh()->billed_in_id)->toBe($bill->id);

    Livewire::test(CreateGstExpense::class)->fillForm(['date' => '2026-05-02', 'party_ledger_id' => $this->party('Landlord', 'supplier')->id, 'reference_no' => 'R-1'])
        ->set('data.items', [['ledger_id' => $rent->id, 'amount' => '1000', 'gst_rate' => '18']])->call('create')->assertHasNoFormErrors();
    $expense = Voucher::query()->ofType(VoucherType::GstExpense)->sole();
    expect((string) $expense->grand_total)->toBe('1180.00');
    Livewire::test(EditGstExpense::class, ['record' => $expense->id])->call('save')->assertHasNoFormErrors();
    expect((string) $expense->refresh()->grand_total)->toBe('1180.00');

    Livewire::test(CreateStockVoucher::class)->fillForm(['date' => '2026-05-02', 'reason' => 'Damaged'])
        ->set('data.items', [['dr_cr' => 'cr', 'product_id' => $widget->id, 'qty' => '1']])->call('create')->assertHasNoFormErrors();
    expect(($this->qty)($widget))->toBe('7.000');
});
