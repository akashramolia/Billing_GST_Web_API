<?php

declare(strict_types=1);

use App\Domain\Accounting\AuditTrail;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Reports\ReportRegistry;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Pages\StockReports;
use App\Filament\App\Resources\Clients\Pages\EditClient;
use App\Filament\App\Support\PanelMenu;
use App\Models\Ledger;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** T-140: history says who changed what (old → new); T-141: four Reports sub-menus. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->user->forceFill(['name' => 'Akash Test'])->save();
    $this->company = $this->makeCompany($this->user);
    $this->client = $this->party('Greesha Engineering');
    $this->widget = $this->product('Cement 50kg', '18', '100', '300');
    Sanctum::actingAs($this->user);
    $this->base = '/api/v1/companies/'.$this->company->id;
});

it('lists voucher edits with the user and each changed field and line', function () {
    $sale = $this->voucher(VoucherType::Sales, [
        'date' => '2026-12-12', 'party_ledger_id' => $this->client->id, 'narration' => 'First',
        'items' => [['product_id' => $this->widget->id, 'qty' => '2', 'rate' => '350']],
    ], $this->user);
    app(VoucherService::class)->update($this->company, $sale->fresh(), VoucherInput::fromArray(VoucherType::Sales, [
        'date' => '2026-12-13', 'party_ledger_id' => $this->client->id, 'narration' => 'Second',
        'items' => [['product_id' => $this->widget->id, 'qty' => '3', 'rate' => '350']],
    ]), $this->user);

    $res = $this->getJson($this->base.'/vouchers/'.$sale->id.'/history')->assertOk();
    $edit = $res->json('data.0');
    $changes = collect($edit['changes'])->keyBy('label');
    expect($edit['event'])->toBe('updated')
        ->and($edit['event_label'])->toBe('Edited')
        ->and($edit['user'])->toBe('Akash Test')
        ->and($changes['Date']['from'])->toBe('12-12-2026')
        ->and($changes['Date']['to'])->toBe('13-12-2026')
        ->and($changes['Narration']['from'])->toBe('First')
        ->and($changes['Narration']['to'])->toBe('Second')
        ->and($changes['Line 1']['from'])->toStartWith('Cement 50kg: 2 × ')
        ->and($changes['Line 1']['to'])->toStartWith('Cement 50kg: 3 × ')
        ->and($changes['Total']['to'])->toBe('1,239.00')
        ->and($changes->has('Updated at'))->toBeFalse()
        ->and($res->json('data.1.event'))->toBe('created');
});

it('records client and product edits with names instead of ids', function () {
    $this->putJson($this->base.'/clients/'.$this->client->id, [
        'name' => 'Greesha Engineering', 'state_id' => $this->state('27'), 'mobile' => '9876543210',
    ])->assertOk();
    $entry = $this->getJson($this->base.'/clients/'.$this->client->id.'/audit')->assertOk()->json('data.0');
    $changes = collect($entry['changes'])->keyBy('label');
    expect($entry['event'])->toBe('updated')
        ->and($entry['user'])->toBe('Akash Test')
        ->and($changes['State']['to'])->toBe('Maharashtra')
        ->and($changes['Mobile']['to'])->toBe('9876543210')
        ->and($entry['summary'])->toContain('changed');

    $this->putJson($this->base.'/products/'.$this->widget->id, ['name' => 'Cement 50kg', 'sales_rate' => '420', 'gst_rate' => '18', 'unit_id' => $this->widget->unit_id])->assertOk();
    $p = $this->getJson($this->base.'/products/'.$this->widget->id.'/audit')->assertOk()->json('data.0.changes');
    expect(collect($p)->firstWhere('field', 'sales_rate'))->toMatchArray(['from' => '100.00', 'to' => '420.00']);
});

it('does not log a save that changes nothing', function () {
    $this->putJson($this->base.'/clients/'.$this->client->id, ['name' => 'Greesha Engineering', 'state_id' => $this->state('24')])->assertOk();
    expect($this->getJson($this->base.'/clients/'.$this->client->id.'/audit')->json('data'))->toBe([]);
});

it('keeps a client audit out of the supplier route', function () {
    $this->getJson($this->base.'/suppliers/'.$this->client->id.'/audit')->assertNotFound();
});

it('covers every report on the report pages and has a menu item for each', function () {
    $this->actingAs($this->user, 'web');
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $keys = collect(Reports::SECTIONS)->flatMap(fn (array $s) => collect($s['groups'])->flatten())->unique();
    $all = collect(array_keys(ReportRegistry::catalogue()))->diff(['receivables', 'payables', 'gst-output'])->sort()->values()->all();
    // The other "quantity sold" reports are chips on the Quantity sold page.
    $menu = [...PanelMenu::reportKeys(), 'quantity-monthly', 'quantity-category', 'quantity-total'];
    expect($keys->sort()->values()->all())->toBe($all)
        ->and(collect($menu)->sort()->values()->all())->toBe($all)
        ->and(Reports::link(['report' => 'balance-sheet']))->toContain('/reports/final')
        ->and(Reports::link(['report' => 'stock-register', 'product_id' => 1]))->toContain('/reports/stock');
});

it('opens a section page on its first report and switches with the chips', function () {
    $this->actingAs($this->user, 'web');
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    $page = Livewire::test(StockReports::class)->assertOk()->assertSee('Quantity sold');
    expect($page->instance()->reportKey())->toBe('stock-category-register');
    $page->call('pickReport', 'stock-register');
    expect($page->instance()->reportKey())->toBe('stock-register');
    $page->call('pickReport', 'balance-sheet');
    expect($page->instance()->reportKey())->toBe('stock-register');
});

it('shows the History menu modal with old and new values on the web', function () {
    $this->putJson($this->base.'/clients/'.$this->client->id, ['name' => 'Greesha Engineering', 'state_id' => $this->state('24'), 'mobile' => '9876543210'])->assertOk();
    $this->actingAs($this->user, 'web');
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(EditClient::class, ['record' => $this->client->id])
        ->mountAction('history')
        ->assertActionMounted('history');

    $html = view('filament.app.audit-history', ['entries' => AuditTrail::present($this->client->fresh())])->render();
    expect($html)->toContain('Akash Test')->toContain('9876543210')->toContain('Edited');
});

it('keeps the sales ledger when an edit does not send it', function () {
    $sales = Ledger::system(SystemLedger::Sales)->id;
    $sale = $this->voucher(VoucherType::Sales, [
        'date' => '2026-12-16', 'party_ledger_id' => $this->client->id, 'main_ledger_id' => $sales,
        'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '100']],
    ], $this->user);
    app(VoucherService::class)->update($this->company, $sale->fresh(), VoucherInput::fromArray(VoucherType::Sales, [
        'date' => '2026-12-17', 'party_ledger_id' => $this->client->id, 'reference_no' => '123',
        'items' => [['product_id' => $this->widget->id, 'qty' => '1', 'rate' => '100']],
    ]), $this->user);

    expect($sale->fresh()->main_ledger_id)->toBe($sales);
    $labels = collect($this->getJson($this->base.'/vouchers/'.$sale->id.'/history')->json('data.0.changes'))->pluck('label');
    expect($labels)->not->toContain('Ledger')->toContain('Reference no.');
});
