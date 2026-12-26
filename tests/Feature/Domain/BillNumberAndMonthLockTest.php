<?php

declare(strict_types=1);

use App\Domain\Accounting\AuditTrail;
use App\Domain\Accounting\MonthLockService;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Filament\Admin\Resources\Accounts\Pages\ViewAccount;
use App\Filament\App\Pages\MonthLocks;
use App\Filament\App\Resources\SalesInvoices\Pages\CreateSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\EditSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Models\BillReference;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\MonthLock;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherSeries;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Changing a bill number (T-226) and locking bills month by month (T-227). */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-07-15 10:00'));
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->customer = $this->party('Ravi Stores');
    $this->bolt = $this->product('Bolt', '18', '1000', '50');
    $this->series = VoucherSeries::query()->where('voucher_type', 'sales')->where('is_default', true)->firstOrFail();
    $this->api = '/api/v1/companies/'.$this->company->id;
    $this->body = fn (string $date = '2026-05-10', array $more = []): array => $more + [
        'date' => $date, 'party_ledger_id' => $this->customer->id,
        'items' => [['product_id' => $this->bolt->id, 'qty' => '1', 'rate' => '100', 'gst_rate' => '18']],
    ];
    $this->bill = fn (string $date = '2026-05-10', array $more = []): Voucher => $this->voucher(VoucherType::Sales, ($this->body)($date, $more));
});

function monthLockAdmin(string $role = User::ROLE_SUPER): User
{
    $admin = User::query()->create(['name' => 'Aristo Admin', 'email' => $role.'@example.com', 'password' => 'Admin#1234']);
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => $role, 'is_active' => true, 'email_verified_at' => now()])->save();

    return $admin;
}

// ---------------------------------------------------------------- bill number

it('changes a bill number everywhere and keeps the books balanced', function () {
    $bill = ($this->bill)();
    $ref = BillReference::query()->where('voucher_id', $bill->id)->firstOrFail();
    $cash = Ledger::query()->whereHas('group', fn ($q) => $q->where('system_key', 'cash_in_hand'))->firstOrFail();
    $receipt = $this->voucher(VoucherType::Receipt, ['date' => '2026-05-12', 'cash_bank_ledger_id' => $cash->id, 'payment_mode' => 'cash',
        'items' => [['ledger_id' => $this->customer->id, 'amount' => '50', 'allocations' => [['type' => 'against', 'bill_reference_id' => $ref->id, 'amount' => '50']]]]]);
    Sanctum::actingAs($this->user);

    $this->putJson("{$this->api}/sales-invoices/{$bill->id}", ($this->body)(more: ['voucher_number' => 'RS/2026-A1']))
        ->assertOk()->assertJsonPath('data.voucher_number', 'RS/2026-A1');

    expect($ref->fresh()->bill_no)->toBe('RS/2026-A1')
        ->and(BillReference::query()->where('voucher_id', $receipt->id)->value('bill_no'))->toBe('RS/2026-A1')
        ->and((string) LedgerEntry::query()->where('voucher_id', $bill->id)->sum('debit'))->toBe((string) LedgerEntry::query()->where('voucher_id', $bill->id)->sum('credit'))
        ->and(AuditTrail::present($bill->fresh())[0]['summary'])->toBe('Number changed');
    $this->getJson("{$this->api}/receipts/{$receipt->id}")->assertJsonPath('data.items.0.allocations.0.bill_no', 'RS/2026-A1');
});

it('keeps the number when an edit does not send one', function () {
    $bill = ($this->bill)();
    Sanctum::actingAs($this->user);
    $this->putJson("{$this->api}/sales-invoices/{$bill->id}", ($this->body)('2026-05-11'))
        ->assertOk()->assertJsonPath('data.voucher_number', $bill->voucher_number);
});

it('refuses a number that is taken, too long for GST, or from a deleted bill', function () {
    $one = ($this->bill)();
    $two = ($this->bill)();
    $three = ($this->bill)();
    app(VoucherService::class)->delete($three, $this->user);
    Sanctum::actingAs($this->user);
    $put = fn (string $no) => $this->putJson("{$this->api}/sales-invoices/{$two->id}", ($this->body)(more: ['voucher_number' => $no]))->assertStatus(422);

    $put($one->voucher_number)->assertJsonPath('code', 'DUPLICATE_NUMBER')->assertJsonStructure(['errors' => ['voucher_number']]);
    $put($three->voucher_number)->assertJsonPath('code', 'DUPLICATE_NUMBER');
    $put('INV/2026-27/000001')->assertJsonPath('code', 'VALIDATION_FAILED');
    $put('INV 5')->assertJsonPath('code', 'VALIDATION_FAILED');
    expect($two->fresh()->voucher_number)->toBe($two->voucher_number);
});

it('never repeats a typed number when giving the next one', function () {
    $other = VoucherSeries::query()->create(['financial_year_id' => $this->series->financial_year_id, 'voucher_type' => 'sales',
        'name' => 'Branch', 'prefix' => 'B/', 'suffix' => '', 'next_number' => 1, 'padding' => 2, 'is_default' => false]);
    $first = ($this->bill)();
    ($this->bill)(more: ['voucher_number' => $this->series->format(5)]);
    ($this->bill)(more: ['voucher_number' => 'B/01']);

    expect(($this->bill)()->voucher_number)->toBe($this->series->format(6))
        ->and(($this->bill)(more: ['series_id' => $other->id])->voucher_number)->toBe('B/02')
        ->and($first->voucher_number)->toBe($this->series->format(1));

    // A format changed to match numbers already typed elsewhere is skipped too.
    ($this->bill)(more: ['voucher_number' => 'ZZ/0001']);
    $zz = VoucherSeries::query()->create(['financial_year_id' => $this->series->financial_year_id, 'voucher_type' => 'sales',
        'name' => 'ZZ', 'prefix' => 'ZZ/', 'suffix' => '', 'next_number' => 1, 'padding' => 4, 'is_default' => false]);
    expect(($this->bill)(more: ['series_id' => $zz->id])->voucher_number)->toBe('ZZ/0002');
});

it('has the bill number on the web form for new and existing bills', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $bill = ($this->bill)();

    Livewire::test(EditSalesInvoice::class, ['record' => $bill->id])->assertOk()
        ->assertFormSet(['voucher_number' => $bill->voucher_number])
        ->fillForm(['voucher_number' => 'WEB/7'])->call('save')->assertHasNoFormErrors();
    expect($bill->fresh()->voucher_number)->toBe('WEB/7');

    $second = ($this->bill)();
    Livewire::test(EditSalesInvoice::class, ['record' => $second->id])
        ->fillForm(['voucher_number' => 'WEB/7'])->call('save')->assertHasFormErrors(['voucher_number']);
    Livewire::test(CreateSalesInvoice::class)->assertFormSet(['voucher_number' => null]);
    Livewire::withQueryParams(['from' => $bill->id])->test(CreateSalesInvoice::class)->assertFormSet(['voucher_number' => null]);
});

// ---------------------------------------------------------------- month lock

it('blocks adding, editing, cancelling, deleting and moving bills in a locked month', function () {
    $may = ($this->bill)('2026-05-10');
    $june = ($this->bill)('2026-06-10');
    Sanctum::actingAs($this->user);
    $this->postJson("{$this->api}/month-locks", ['month' => '2026-05'])->assertOk()
        ->assertJsonPath('data.1.month', '2026-05')->assertJsonPath('data.1.is_locked', true)->assertJsonPath('data.1.locked_by', 'Owner')
        ->assertJsonPath('meta.can_unlock', true)->assertJsonPath('meta.totals.locked', 1)->assertJsonPath('meta.totals.sales', 2);

    $url = "{$this->api}/sales-invoices";
    $blocked = fn ($r) => $r->assertStatus(422)->assertJsonPath('code', 'MONTH_LOCKED');
    $blocked($this->postJson($url, ($this->body)('2026-05-31')));
    $blocked($this->putJson("{$url}/{$may->id}", ($this->body)('2026-05-10', ['voucher_number' => 'X/1'])));
    $blocked($this->putJson("{$url}/{$may->id}", ($this->body)('2026-06-01')));
    $blocked($this->putJson("{$url}/{$june->id}", ($this->body)('2026-05-01')));
    $blocked($this->postJson("{$url}/{$may->id}/cancel", ['reason' => 'x']));
    $blocked($this->deleteJson("{$url}/{$may->id}"));

    $this->getJson("{$url}/{$may->id}")->assertOk()->assertJsonPath('data.month_locked', true);
    $this->getJson("{$url}/{$june->id}")->assertOk()->assertJsonPath('data.month_locked', false);
    $this->putJson("{$url}/{$june->id}", ($this->body)('2026-06-11'))->assertOk();
    $this->postJson($url, ($this->body)('2026-04-30'))->assertCreated();
});

it('does not let the business unlock when the setting says admin, but an admin logged in as them can', function () {
    config(['billing.month_unlock_by' => 'admin']);
    app(MonthLockService::class)->lock($this->company, '2026-05', $this->user);
    $token = $this->user->createToken('phone')->plainTextToken;
    $this->deleteJson("{$this->api}/month-locks/2026-05", [], ['Authorization' => 'Bearer '.$token])
        ->assertStatus(422)->assertJsonPath('code', 'MONTH_UNLOCK_NOT_ALLOWED');
    expect(MonthLock::query()->count())->toBe(1);

    $admin = monthLockAdmin();
    app('auth')->forgetGuards();
    // As SubscriberAdmin::issueImpersonationToken makes it: a token with no expiry is not an impersonation (security review, Dec 2026).
    $asOwner = $this->user->createToken('impersonation:'.$admin->id, ['*'], now()->addHours(2))->plainTextToken;
    $this->deleteJson("{$this->api}/month-locks/2026-05", [], ['Authorization' => 'Bearer '.$asOwner])
        ->assertOk()->assertJsonPath('meta.can_unlock', true)->assertJsonPath('data.1.is_locked', false);

    $history = AuditTrail::present($this->company);
    expect($history[0]['summary'])->toBe('May 2026 unlocked')->and($history[0]['user'])->toBe('Aristo Admin')
        ->and($history[1]['summary'])->toBe('May 2026 locked');
    ($this->bill)('2026-05-20');
});

it('lets the business unlock its own month', function () {
    app(MonthLockService::class)->lock($this->company, '2026-05', $this->user);
    Sanctum::actingAs($this->user);
    $this->deleteJson("{$this->api}/month-locks/2026-05")->assertOk()->assertJsonPath('meta.totals.locked', 0);
    expect(AuditTrail::present($this->company)[0]['user'])->toBe('Owner');
    ($this->bill)('2026-05-20');
});

it('unlocks from the admin API, only for the admin of that subscriber', function () {
    $lock = app(MonthLockService::class)->lock($this->company, '2026-05', $this->user);
    app(CurrentCompany::class)->set(null);
    $url = '/api/v1/admin/accounts/'.$this->user->account_id.'/month-locks';

    $this->getJson($url, ['Authorization' => 'Bearer '.$this->user->createToken('t')->plainTextToken])->assertForbidden();
    Sanctum::actingAs(monthLockAdmin(User::ROLE_GROUP));
    $this->getJson($url)->assertNotFound();
    $this->deleteJson("{$url}/{$lock->id}")->assertNotFound();

    Sanctum::actingAs(monthLockAdmin());
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.label', 'May 2026')->assertJsonPath('data.0.company_name', 'ABC Traders');
    $other = $this->makeUser();
    $this->deleteJson("/api/v1/admin/accounts/{$other->account_id}/month-locks/{$lock->id}")->assertNotFound();
    $this->deleteJson("{$url}/{$lock->id}")->assertNoContent();
    expect(MonthLock::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('keeps month locks inside their company', function () {
    app(MonthLockService::class)->lock($this->company, '2026-05', $this->user);
    $stranger = $this->makeUser();
    $theirs = $this->makeCompany($stranger);
    Sanctum::actingAs($stranger);

    $this->getJson("{$this->api}/month-locks")->assertNotFound();
    $this->postJson("{$this->api}/month-locks", ['month' => '2026-06'])->assertNotFound();
    $this->deleteJson("{$this->api}/month-locks/2026-05")->assertNotFound();
    $this->getJson("/api/v1/companies/{$theirs->id}/month-locks")->assertOk()->assertJsonPath('meta.totals.locked', 0);
});

it('refuses future months and months outside the books', function (string $month) {
    app(MonthLockService::class)->lock($this->company, $month, $this->user);
})->with(['2026-08', '2025-12', '2026-13'])->throws(DomainException::class);

it('locks and unlocks from the web page and shows locked bills read-only', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $bill = ($this->bill)('2026-05-10');

    Livewire::test(MonthLocks::class)->assertSee('May 2026')->assertDontSee('August 2026')
        ->callAction('lock', arguments: ['month' => '2026-05'])->assertNotified('May 2026 locked')
        ->assertDontSee(MonthLockService::UNLOCK_HINT);
    expect(MonthLock::query()->value('month'))->toBe('2026-05');

    Livewire::test(EditSalesInvoice::class, ['record' => $bill->id])->assertOk()->assertSee('May 2026 is locked')
        ->assertFormFieldDisabled('voucher_number')->assertActionHidden('cancel')->assertActionHidden('delete');
    Livewire::test(ListSalesInvoices::class)->assertOk()->assertCanSeeTableRecords([$bill]);

    Livewire::test(MonthLocks::class)->callAction('unlock', arguments: ['month' => '2026-05'])->assertNotified('May 2026 unlocked');
    expect(MonthLock::query()->count())->toBe(0);

    config(['billing.month_unlock_by' => 'admin']);
    Livewire::test(MonthLocks::class)->assertSee(MonthLockService::UNLOCK_HINT)->assertActionHidden('unlock', ['month' => '2026-05']);
});

it('unlocks chosen months from the subscriber page of the admin panel', function () {
    $may = app(MonthLockService::class)->lock($this->company, '2026-05', $this->user);
    app(MonthLockService::class)->lock($this->company, '2026-06', $this->user);
    app(CurrentCompany::class)->set(null);
    $this->actingAs(monthLockAdmin());
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewAccount::class, ['record' => $this->user->account_id])->assertOk()
        ->assertSee('ABC Traders: May 2026')
        ->callAction('unlockMonths', ['locks' => [$may->id]])->assertHasNoActionErrors();
    expect(MonthLock::query()->withoutGlobalScopes()->pluck('month')->all())->toBe(['2026-06']);
});
