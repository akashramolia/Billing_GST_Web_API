<?php

declare(strict_types=1);

use App\Actions\Account\TeamActions;
use App\Domain\Access\Access;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\Features;
use App\Domain\Saas\PlanGate;
use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Admin\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Admin\Resources\Plans\Pages\ManagePlans;
use App\Filament\App\Pages\EInvoiceGenerate;
use App\Filament\App\Pages\EInvoiceLogin;
use App\Filament\App\Pages\EwayBillGenerate;
use App\Filament\App\Pages\EwayBillLogin;
use App\Filament\App\Pages\ExportXml;
use App\Filament\App\Pages\GstReports;
use App\Filament\App\Pages\ImportFlipkart;
use App\Filament\App\Pages\ImportMeesho;
use App\Filament\App\Pages\ImportSalesXml;
use App\Filament\App\Pages\PortalReports;
use App\Filament\App\Pages\PurchaseFromPdf;
use App\Filament\App\Pages\TallySync;
use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Filament\Facades\Filament;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** T-277: plans and what each of them opens, on the web and the API (module 32). */
beforeEach(function () {
    $this->user = $this->makeUser('owner@example.com');
    $this->company = $this->makeCompany($this->user, attrs: ['gstin' => '24AAACC1206D1ZM']);
    $this->base = '/api/v1/companies/'.$this->company->id;
});

/** Puts the subscriber on a plan and signs them in afresh. */
function onPlan(string $code): User
{
    $t = test();
    $t->user->account->update(['plan_id' => Plan::query()->where('code', $code)->value('id')]);
    $user = User::query()->findOrFail($t->user->id);
    app('auth')->forgetGuards();
    Sanctum::actingAs($user);

    return $user;
}

/** The same in the web panel. */
function onPlanWeb(string $code): User
{
    $user = onPlan($code);
    app('auth')->forgetGuards();
    app('auth')->shouldUse('web');
    test()->actingAs($user, 'web');
    Filament::setCurrentPanel('app');
    Filament::setTenant(test()->company->fresh());

    return $user;
}

function superAdmin(): User
{
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'Admin#1234']);
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => 'super', 'email_verified_at' => now()])->save();

    return $admin;
}

it('gives each plan its features and limits', function (string $code, ?int $companies, ?int $users, array $missing) {
    $plan = Plan::query()->where('code', $code)->firstOrFail();

    expect($plan->limit('max_companies'))->toBe($companies)->and($plan->limit('max_users'))->toBe($users)
        ->and(array_values(array_filter(array_keys(Features::ALL), fn (string $f): bool => ! $plan->includes($f))))->toBe($missing);
})->with([
    ['free', 1, 1, array_keys(Features::ALL)],
    ['silver', 2, 3, ['e_invoice', 'gst_matching', 'online_sales', 'tally_sync']],
    ['gold', 5, 10, ['tally_sync']],
    ['platinum', null, null, []],
]);

it('puts a new sign-up on Free and leaves the admin\'s changes to a plan alone on the next deploy', function () {
    $id = $this->postJson('/api/v1/auth/register', ['name' => 'New', 'business_name' => 'New Biz', 'email' => 'new@example.com', 'mobile' => '9876543219',
        'password' => 'Secret#123', 'password_confirmation' => 'Secret#123', 'device_name' => 't'])->assertCreated()->json('data.user.account.id');
    expect(Account::query()->findOrFail($id)->plan->code)->toBe('free');

    Plan::query()->where('code', 'gold')->update(['price' => '3499']);
    (new PlansSeeder)->run();
    expect((string) Plan::query()->where('code', 'gold')->value('price'))->toBe('3499.00')->and(Plan::query()->count())->toBe(4);
});

it('keeps every feature for those who signed up before the plans', function () {
    $migration = require database_path('migrations/2026_12_25_200000_keep_existing_subscribers_on_early_plan.php');
    onPlan('free');
    $migration->up();
    (new PlansSeeder)->run();

    $account = Account::query()->findOrFail($this->user->account_id);
    expect($account->plan->code)->toBe('early')->and($account->plan->is_active)->toBeFalse()
        ->and(app(PlanGate::class)->unavailable($account))->toBe(['tally_sync']) // off until the admin turns it on for them
        ->and(Plan::query()->where('code', 'free')->firstOrFail()->includes('eway_bill'))->toBeFalse();

    $migration->down();
    expect($account->fresh()->plan->code)->toBe('free')->and(Plan::query()->where('code', 'early')->exists())->toBeFalse();
});

it('refuses features outside the plan on the API without a word about plans', function () {
    $calls = [
        ['getJson', '/eway-bills'], ['getJson', '/eway-bills/pending'], ['getJson', '/e-invoices'], ['getJson', '/gst-statements'],
        ['getJson', '/reports/gstr-2b'], ['getJson', '/reports/eway-bill-register'], ['getJson', '/exports/books-xml'], ['getJson', '/exports/tally-sales'],
        ['postJson', '/purchases/from-pdf'], ['postJson', '/imports', ['type' => 'meesho']], ['putJson', '/portal-logins/eway'],
    ];
    onPlan('free');
    foreach ($calls as $call) {
        $response = $this->{$call[0]}($this->base.$call[1], $call[2] ?? []);
        $response->assertForbidden()->assertJsonPath('code', 'NOT_AVAILABLE');
        expect($response->getContent())->not->toMatch('/\bplans?\b|upgrade/i');
    }
    foreach (['/reports/gstr-1', '/reports/gstr-3b', '/reports/balance-sheet', '/dashboard', '/vouchers'] as $path) {
        expect($this->getJson($this->base.$path)->json('code'))->toBeNull($path);
    }
    onPlan('silver');
    $this->getJson($this->base.'/eway-bills')->assertOk();
    $this->getJson($this->base.'/e-invoices')->assertForbidden();
    $this->getJson($this->base.'/portal-logins')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.service', 'eway');
    onPlan('gold');
    $this->getJson($this->base.'/e-invoices')->assertOk();
    $this->getJson($this->base.'/reports/gstr-2b')->assertOk();
});

it('tells the app what to leave out, never the plan', function () {
    onPlan('silver');
    $response = $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.unavailable', ['e_invoice', 'gst_matching', 'online_sales', 'tally_sync']);
    expect($response->getContent())->not->toMatch('/plan|silver/i');
    onPlan('free');
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.unavailable', [...array_keys(Features::ALL), 'portal_logins', 'create_company', 'add_user', 'team']);
    onPlan('silver');
    expect(collect($this->getJson('/api/v1/reports')->json('data'))->pluck('key'))->toContain('gstr-1', 'eway-bill-register')->not->toContain('gstr-2a', 'e-invoice-register');
});

it('limits companies and users', function () {
    onPlan('free');
    $this->postJson('/api/v1/companies', ['name' => 'Second', 'state_id' => $this->state('24'), 'books_begin_date' => '2026-04-01'])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_AVAILABLE')->assertJsonPath('message', DomainException::NOT_AVAILABLE);

    $add = fn (string $email) => $this->postJson('/api/v1/users', ['name' => 'Staff', 'email' => $email, 'password' => 'password123',
        'account_role_id' => $this->user->account->roles()->value('id'), 'company_ids' => [$this->company->id]]);
    $add('a@example.com')->assertUnprocessable()->assertJsonPath('code', 'NOT_AVAILABLE');
    onPlan('silver');
    $add('a@example.com')->assertCreated();
    $add('b@example.com')->assertCreated();
    $add('c@example.com')->assertUnprocessable();

    // A smaller plan never locks out people who were added before.
    $owner = onPlan('free');
    expect($owner->account->users()->count())->toBe(3);
    expect(fn () => app(TeamActions::class)->addUser($owner, ['name' => 'X', 'email' => 'x@example.com', 'account_role_id' => 1]))
        ->toThrow(DomainException::class, 'Your plan does not allow more users.');
});

it('opens web pages by plan', function () {
    $pages = [
        'eway_bill' => [EwayBillGenerate::class, EwayBillLogin::class, PortalReports::class], 'purchase_pdf' => [PurchaseFromPdf::class], 'xml_transfer' => [ImportSalesXml::class, ExportXml::class],
        'e_invoice' => [EInvoiceGenerate::class, EInvoiceLogin::class], 'online_sales' => [ImportMeesho::class, ImportFlipkart::class], 'tally_sync' => [TallySync::class],
    ];
    $this->user->account->update(['tally_sync' => true]);
    foreach (['free', 'silver', 'gold', 'platinum'] as $code) {
        $user = onPlanWeb($code);
        foreach ($pages as $feature => $classes) {
            foreach ($classes as $page) {
                expect($page::canAccess())->toBe($user->account->plan->includes($feature), "{$page} on {$code}");
            }
        }
        expect(GstReports::canAccess())->toBeTrue()->and(Access::report('gstr-2a'))->toBe(in_array($code, ['gold', 'platinum'], true));
    }
    $this->get(ExportXml::getUrl())->assertOk();
    onPlanWeb('free');
    $this->get(ExportXml::getUrl())->assertForbidden();
});

it('shows the plans on the web to the owner', function () {
    onPlanWeb('silver');
    $this->get('/app/'.$this->company->slug.'/plans')->assertOk()
        ->assertSee('Your plan: Silver')->assertSee('₹1,499 a year')->assertSee('Tally sync')->assertDontSee('Early subscriber');
});

it('lets the main admin change a plan and a subscriber\'s plan', function () {
    $this->actingAs(superAdmin());
    Filament::setCurrentPanel('admin');
    $account = $this->user->account;
    $gold = Plan::query()->where('code', 'gold')->firstOrFail();

    Livewire::test(ListAccounts::class)->callTableAction('changePlan', $account, ['plan_id' => $gold->id])->assertHasNoTableActionErrors();
    expect($account->fresh()->plan_id)->toBe($gold->id)
        ->and(Subscription::query()->where('account_id', $account->id)->orderBy('id')->pluck('status')->all())->toBe(['ended', 'active'])
        ->and($account->fresh()->subscription->plan_id)->toBe($gold->id);

    Livewire::test(ManagePlans::class)->callTableAction('edit', $gold, ['price' => '3999', 'limits' => ['max_companies' => '', 'max_users' => '4', 'features' => ['e_invoice']]])->assertHasNoTableActionErrors();
    expect($gold->fresh()->limits)->toEqual(['max_companies' => null, 'max_users' => 4, 'features' => ['e_invoice']])->and($gold->fresh()->priceText())->toBe('₹3,999 a year');

    $platinum = Plan::query()->where('code', 'platinum')->firstOrFail();
    Livewire::test(ManagePlans::class)->callTableAction('edit', $platinum, ['price' => '5999'])->assertHasNoTableActionErrors();
    expect($platinum->fresh()->limits['features'])->toBe(['*']);
});

it('lets nobody else change a subscriber\'s plan', function () {
    $group = superAdmin();
    $group->forceFill(['admin_role' => 'group'])->save();

    app(SubscriberAdmin::class)->setPlan($group, $this->user->account, Plan::query()->where('code', 'gold')->firstOrFail());
})->throws(DomainException::class);
