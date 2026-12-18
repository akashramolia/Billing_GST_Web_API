<?php

declare(strict_types=1);

use App\Actions\Account\ProfileActions;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Filament\App\Pages\SalesPurchaseReports;
use App\Filament\App\Pages\Tenancy\EditCompany;
use App\Filament\App\Resources\Clients\Pages\EditClient;
use App\Filament\App\Resources\Groups\GroupResource;
use App\Filament\App\Resources\Groups\Pages\CreateGroup;
use App\Filament\App\Resources\SalesInvoices\Pages\CreateSalesInvoice;
use App\Filament\App\Support\RelationManagers\OutstandingBillsRelationManager;
use App\Filament\App\Support\VoucherLinks;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\Product;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Screens the mobile app has that the web panel now has too (profile, party tabs, groups, low stock, company delete). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
});

function webPanel(object $test): void
{
    $test->actingAs($test->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($test->company);
}

it('saves the business name from the app profile and returns it with the plan', function () {
    Sanctum::actingAs($this->user);

    $this->putJson('/api/v1/auth/me', ['name' => 'Akash', 'business_name' => 'Aristo Traders', 'mobile' => '9876543210'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Akash')
        ->assertJsonPath('data.business_name', 'Aristo Traders')
        ->assertJsonPath('data.account.name', 'Aristo Traders');

    expect($this->user->account->fresh()->name)->toBe('Aristo Traders');
});

it('schedules account deletion and signs out every device', function () {
    $this->user->createToken('phone');

    app(ProfileActions::class)->requestDeletion($this->user, 'web panel');

    expect($this->user->account->fresh()->deletion_requested_at)->not->toBeNull()
        ->and($this->user->tokens()->count())->toBe(0);
});

it('lists only goods at or below their low-stock alert', function () {
    $low = $this->product('Bolt', '18', '5', '10');
    $low->update(['min_stock_alert' => '5']);
    $fine = $this->product('Nut', '18', '50', '10');
    $fine->update(['min_stock_alert' => '5']);
    $this->product('Washer', '18', '0', '0');

    expect(Product::query()->lowStock()->pluck('name')->all())->toBe(['Bolt']);
});

it('shows a client\'s history and pending bills and opens a new invoice for them', function () {
    webPanel($this);
    $client = $this->party('Ravi Stores');
    $product = $this->product('Bolt', '18', '10', '50');
    $invoice = $this->voucher(VoucherType::Sales, ['date' => '2026-05-01', 'party_ledger_id' => $client->id,
        'items' => [['product_id' => $product->id, 'qty' => '1', 'rate' => '100']]]);
    $paid = $this->voucher(VoucherType::Sales, ['date' => '2026-05-02', 'party_ledger_id' => $client->id,
        'items' => [['product_id' => $product->id, 'qty' => '1', 'rate' => '100']]]);
    $settled = BillReference::query()->where('voucher_id', $paid->id)->firstOrFail();
    $this->voucher(VoucherType::Receipt, ['date' => '2026-05-03', 'cash_bank_ledger_id' => Ledger::system(SystemLedger::Cash)->id, 'payment_mode' => 'cash',
        'items' => [['ledger_id' => $client->id, 'amount' => (string) $paid->grand_total,
            'allocations' => [['type' => 'against', 'bill_reference_id' => $settled->id, 'amount' => (string) $paid->grand_total]]]]]);

    // The History tab became a "Sales invoices" item in the ⋮ menu: the sales register filtered to the client (T-140).
    Livewire::test(EditClient::class, ['record' => $client->id])
        ->assertOk()
        ->assertActionExists('sales')
        ->assertActionExists('history');
    $register = Livewire::withQueryParams(['report' => 'sales-register', 'party_id' => $client->id, 'group_by' => 'none'])
        ->test(SalesPurchaseReports::class)->instance()->result();
    expect(collect($register['rows'])->pluck('id')->filter()->values()->all())->toContain($invoice->id, $paid->id);

    $pending = BillReference::query()->where('voucher_id', $invoice->id)->firstOrFail();
    Livewire::test(OutstandingBillsRelationManager::class, ['ownerRecord' => $client, 'pageClass' => EditClient::class])
        ->assertOk()
        ->assertCanSeeTableRecords([$pending])
        ->assertCanNotSeeTableRecords([$settled]);

    expect(VoucherLinks::create(VoucherType::Sales, $client->id))->toContain('party='.$client->id);

    Livewire::withQueryParams(['party' => $client->id])
        ->test(CreateSalesInvoice::class)
        ->assertSet('data.party_ledger_id', $client->id);
});

it('links a group to its ledgers and starts a sub-group under it', function () {
    webPanel($this);
    $group = AccountGroup::query()->where('name', 'Indirect Expenses')->firstOrFail();

    expect(urldecode(GroupResource::ledgersUrl($group)))->toContain('filters[group_id][value]='.$group->id);

    Livewire::withQueryParams(['parent' => $group->id])
        ->test(CreateGroup::class)
        ->assertSet('data.parent_id', $group->id);
});

it('deletes a company without vouchers from the web, and hides delete once it has vouchers', function () {
    webPanel($this);
    $spare = $this->makeCompany($this->user, attrs: ['name' => 'Spare Co']);
    Filament::setTenant($spare);

    Livewire::test(EditCompany::class)
        ->assertActionVisible('deleteCompany')
        ->callAction('deleteCompany');

    expect(Company::withTrashed()->whereKey($spare->id)->exists())->toBeFalse();

    Filament::setTenant($this->company);
    app(CurrentCompany::class)->set($this->company);
    $client = $this->party('Ravi Stores');
    $product = $this->product('Bolt', '18', '10', '50');
    $this->voucher(VoucherType::Sales, ['date' => '2026-05-01', 'party_ledger_id' => $client->id,
        'items' => [['product_id' => $product->id, 'qty' => '1', 'rate' => '100']]]);

    Livewire::test(EditCompany::class)->assertActionHidden('deleteCompany');
});

it('deletes a new company with its default masters and opening stock through the API', function () {
    Sanctum::actingAs($this->user);
    $spare = $this->makeCompany($this->user, attrs: ['name' => 'Spare Co']);
    $this->product('Bolt', '18', '10', '50');
    $this->party('Ravi Stores');

    $this->deleteJson('/api/v1/companies/'.$spare->id)->assertNoContent();

    expect(Company::withTrashed()->whereKey($spare->id)->exists())->toBeFalse()
        ->and(Ledger::withoutGlobalScopes()->where('company_id', $spare->id)->count())->toBe(0)
        ->and(AccountGroup::withoutGlobalScopes()->where('company_id', $spare->id)->count())->toBe(0);
});
