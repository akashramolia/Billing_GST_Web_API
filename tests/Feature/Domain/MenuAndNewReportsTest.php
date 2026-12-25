<?php

declare(strict_types=1);

use App\Domain\Reports\ReportRegistry;
use App\Enums\SystemLedger;
use App\Enums\VoucherType as T;
use App\Filament\App\Pages\AdminReports;
use App\Filament\App\Resources\CreditNotes\Pages\ListCreditNotes;
use App\Filament\App\Resources\CreditNotesWithoutStock\Pages\CreateCreditNoteWithoutStock;
use App\Filament\App\Resources\CreditNotesWithoutStock\Pages\EditCreditNoteWithoutStock;
use App\Filament\App\Resources\CreditNotesWithoutStock\Pages\ListCreditNotesWithoutStock;
use App\Filament\App\Support\PanelMenu;
use App\Filament\App\Support\VoucherLinks;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\StockMovement;
use App\Models\Voucher;
use App\Support\Money;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** The nine-heading menu (T-236), notes without stock on the web (T-237) and the reports added with it (T-238). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->cust = $this->party('Cust GJ');
    $this->sup = $this->party('Supplier', 'supplier');
    $this->widget = $this->product('Widget', '18', '10', '50');
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
});

function reportOf(string $key, array $filters = []): array
{
    return ReportRegistry::make($key)->run($filters + ['from' => '2026-04-01', 'to' => '2027-03-31']);
}

it('shows the menu headings in the given order', function () {
    $html = $this->get(AdminReports::getUrl())->assertOk()->getContent();
    preg_match_all('/data-group-label="([^"]+)"/', $html, $m);
    expect(array_map('html_entity_decode', $m[1]))->toBe(PanelMenu::GROUPS);
    foreach (['GST sales register', 'Credit note without stock', 'Supplier-wise purchase', 'Trading &amp; profit loss', 'Data import &amp; export'] as $label) {
        expect($html)->toContain($label);
    }
});

it('lets every heading and sub-heading open and close, with cash book and bank book under Accounting voucher', function () {
    $html = $this->get(AdminReports::getUrl())->assertOk()->getContent();
    expect(substr_count($html, 'class="fi-sidebar-group-btn"'))->toBe(count(PanelMenu::GROUPS))
        ->and(preg_match_all('/<button[^>]*fi-sidebar-group-collapse-btn/s', $html))->toBe(count(PanelMenu::GROUPS))
        ->and(substr_count($html, "localStorage.getItem('aristo-menu:"))->toBe(15);
    $accounting = strstr(strstr($html, 'data-group-label="Accounting voucher"'), 'data-group-label="GST expenses voucher"', true);
    expect($accounting)->toContain('report=cash-book')->toContain('/bank-book"');
});

it('sends an old report link to the page that now holds the report', function () {
    Livewire::withQueryParams(['report' => 'sales-register', 'party_id' => $this->cust->id])->test(AdminReports::class)
        ->assertRedirectContains('/reports/books?report=sales-register&party_id='.$this->cust->id);
});

it('saves and edits a credit note without stock on the web', function () {
    $ledger = Ledger::system(SystemLedger::SalesReturn);
    Livewire::test(CreateCreditNoteWithoutStock::class)
        ->fillForm(['date' => '2026-12-20', 'party_ledger_id' => $this->cust->id, 'reason' => 'Rate difference',
            'items' => [['ledger_id' => $ledger->id, 'amount' => '1000', 'gst_rate' => '18']]])
        ->call('create')->assertHasNoFormErrors();
    $note = Voucher::query()->where('voucher_type', 'credit_note')->sole();
    expect($note->note_type)->toBe('financial')->and($note->taxable_total)->toBe('1000.00')->and($note->grand_total)->toBe('1180.00')
        ->and(StockMovement::query()->where('voucher_id', $note->id)->count())->toBe(0)
        ->and((string) Money::sum(LedgerEntry::query()->where('voucher_id', $note->id)->pluck('debit')))->toBe('1180.00')
        ->and(VoucherLinks::edit($note))->toContain('/credit-notes-without-stock/');

    // Opening and saving again must not add the GST a second time.
    Livewire::test(EditCreditNoteWithoutStock::class, ['record' => $note->id])->call('save')->assertHasNoFormErrors();
    expect($note->fresh()->grand_total)->toBe('1180.00');

    Livewire::test(ListCreditNotesWithoutStock::class)->assertCanSeeTableRecords([$note]);
    Livewire::test(ListCreditNotes::class)->assertCanNotSeeTableRecords([$note]);

    Sanctum::actingAs($this->user);
    $list = '/api/v1/companies/'.$this->company->id.'/credit-notes?note_type=';
    $this->getJson($list.'financial')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($list.'item')->assertOk()->assertJsonCount(0, 'data');
});

it('reports purchases by supplier, product and month less debit notes', function () {
    $bill = $this->voucher(T::Purchase, ['date' => '2026-11-10', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-1', 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '60']]]);
    $this->voucher(T::DebitNote, ['date' => '2026-12-11', 'party_ledger_id' => $this->sup->id, 'original_voucher_id' => $bill->id, 'reason' => 'Return', 'items' => [['product_id' => $this->widget->id, 'qty' => '2', 'rate' => '60']]]);
    [$rows, $meta] = reportOf('purchase-register-supplier');
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['name' => 'Supplier', 'ledger_id' => $this->sup->id, 'qty_sold' => '10.000', 'qty_returned' => '2.000', 'qty' => '8.000', 'taxable' => '480.00', 'total' => '566.40'])
        ->and($meta['columns'][0]['label'])->toBe('Supplier');
    expect(reportOf('purchase-register-product')[0][0])->toMatchArray(['name' => 'Widget', 'qty' => '8.000', 'cgst' => '43.20']);
    expect(reportOf('purchase-summary-monthly')[0])->toHaveCount(1)
        ->and(reportOf('purchase-summary-monthly')[0][0])->toMatchArray(['month' => 'Nov 2026', 'invoices' => 1, 'amount' => '708.00']);
    // Sales reports stay free of purchases.
    expect(reportOf('sales-register-product')[0])->toBe([]);
});

it('ties the GST registers to the tax ledgers', function () {
    $sale = $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '4', 'rate' => '100']]]);
    $this->voucher(T::CreditNote, ['date' => '2026-12-16', 'party_ledger_id' => $this->cust->id, 'original_voucher_id' => $sale->id, 'reason' => 'Return', 'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '100']]]);
    $this->voucher(T::Purchase, ['date' => '2026-12-10', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-1', 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '60']]]);
    $net = fn (SystemLedger $l): string => (string) Money::sum(LedgerEntry::query()->where('ledger_id', Ledger::system($l)->id)->pluck('debit'))
        ->minus(Money::sum(LedgerEntry::query()->where('ledger_id', Ledger::system($l)->id)->pluck('credit')))->abs();

    [$rows, $meta] = reportOf('gst-output-register');
    expect($rows)->toHaveCount(2)->and($rows[1]['taxable'])->toBe('-100.00')->and($meta['totals']['cgst'])->toBe($net(SystemLedger::OutputCgst))->toBe('27.00');
    expect(reportOf('gst-itc-register')[1]['totals']['sgst'])->toBe($net(SystemLedger::InputSgst))->toBe('54.00');
});

it('shows opening, in, out and closing stock by category', function () {
    $this->voucher(T::Purchase, ['date' => '2026-11-10', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'B-1', 'items' => [['product_id' => $this->widget->id, 'qty' => '10', 'rate' => '60']]]);
    $this->voucher(T::Sales, ['date' => '2026-12-15', 'party_ledger_id' => $this->cust->id, 'items' => [['product_id' => $this->widget->id, 'qty' => '12', 'rate' => '100']]]);
    [$rows, $meta] = reportOf('stock-category-register', ['from' => '2026-12-01', 'to' => '2026-12-31']);
    // Opening 10@50 + 10@60 = 1100; 12 out by FIFO leaves 8@60 = 480.
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['name' => 'Uncategorised', 'opening_qty' => '20.000', 'in_qty' => '0.000', 'out_qty' => '12.000', 'qty' => '8.000', 'opening_value' => '1100.00', 'value' => '480.00'])
        ->and($meta['totals']['value'])->toBe('480.00');
});
