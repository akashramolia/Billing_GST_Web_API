<?php

declare(strict_types=1);

use App\Actions\Account\TeamActions;
use App\Domain\Access\Access;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\Features;
use App\Domain\Saas\SubscriberAdmin;
use App\Domain\TallySync\Connections;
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
use App\Models\TallyConnection;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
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

function plansAdmin(): User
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
    ['premium', 2, 3, ['e_invoice', 'gst_matching', 'online_sales', 'tally_sync']],
    ['elite', 5, 10, ['tally_sync']],
    ['ultimate', null, null, []],
]);

it('puts a new sign-up on Free and leaves the admin\'s changes to a plan alone on the next deploy', function () {
    $id = $this->postJson('/api/v1/auth/register', ['name' => 'New', 'business_name' => 'New Biz', 'email' => 'new@example.com', 'mobile' => '9876543219',
        'password' => 'Secret#123', 'password_confirmation' => 'Secret#123', 'device_name' => 't'])->assertCreated()->json('data.user.account.id');
    expect(Account::query()->findOrFail($id)->plan->code)->toBe('free');

    Plan::query()->where('code', 'elite')->update(['price' => '3499']);
    (new PlansSeeder)->run();
    expect((string) Plan::query()->where('code', 'elite')->value('price'))->toBe('3499.00')->and(Plan::query()->count())->toBe(5);
});

it('limits those who signed up before the plans, and deletes nothing', function () {
    $migration = require database_path('migrations/2026_12_25_200000_limit_free_plan_to_basic.php');
    $migration->down();
    onPlan('free');
    $account = Account::query()->findOrFail($this->user->account_id);
    $account->update(['tally_sync' => true]);
    expect($account->fresh()->plan->includes('eway_bill'))->toBeTrue();
    $connection = app(CurrentCompany::class)->runAs($this->company, function () {
        $connection = new TallyConnection;
        $connection->fill(['status' => TallyConnection::ACTIVE, 'token_hash' => hash('sha256', 'x'), 'cursors' => ['voucher' => 5]])->save();

        return $connection;
    });
    $companies = $account->companies()->count();

    $migration->up();
    $connection->refresh();
    expect($account->fresh()->plan->name)->toBe('Basic')->and($account->fresh()->plan->includes('eway_bill'))->toBeFalse()
        ->and($account->companies()->count())->toBe($companies)
        ->and($connection->status)->toBe(TallyConnection::OFF)->and($connection->token_hash)->toBeNull()->and($connection->cursors)->toBe(['voucher' => 5]);
    $this->getJson($this->base.'/ledgers')->assertOk();
});

it('lets the admin give a subscriber any plan, and ends the Tally sync when the plan has none', function () {
    $admin = plansAdmin();
    $account = Account::query()->findOrFail($this->user->account_id);
    $account->update(['tally_sync' => true]);
    $service = app(SubscriberAdmin::class);
    expect(array_values(Plan::options()))->toBe(['Basic', 'Premium', 'Elite', 'Ultimate', 'Partner']);
    $connect = fn () => app(CurrentCompany::class)->runAs($this->company, fn () => tap(app(Connections::class)->for($this->company), fn (TallyConnection $c) => $c->fill(['status' => TallyConnection::ACTIVE])->save()));
    foreach (['free', 'premium', 'elite', 'partner', 'ultimate'] as $code) {
        $connection = $connect();
        $service->setPlan($admin, $account, Plan::query()->where('code', $code)->firstOrFail());
        expect($account->fresh()->plan->code)->toBe($code)
            ->and($connection->fresh()->status)->toBe($code === 'ultimate' ? TallyConnection::ACTIVE : TallyConnection::OFF);
    }
    $ultimate = $account->fresh()->plan;
    $ultimate->update(['limits' => ['features' => ['eway_bill']] + $ultimate->limits]);
    $service->planEdited($ultimate);
    expect($connection->fresh()->status)->toBe(TallyConnection::OFF);
});

it('moves the Basic subscribers of a group admin who had no plan', function () {
    $admin = plansAdmin();
    $service = app(SubscriberAdmin::class);
    $group = $service->createGroupAdmin($admin, ['name' => 'Old', 'email' => 'old@example.com', 'password' => 'password123']);
    $group->forceFill(['admin_plan_id' => null])->save();
    $account = $service->create($group->fresh(), ['name' => 'A', 'business_name' => 'A Traders', 'email' => 'a@example.com', 'password' => 'password123']);
    expect($account->plan->code)->toBe('free');
    $service->updateGroupAdmin($admin, $group->fresh(), ['admin_plan_id' => Plan::query()->where('code', 'partner')->value('id')]);
    expect($account->fresh()->plan->code)->toBe('partner');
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
    onPlan('premium');
    $this->getJson($this->base.'/eway-bills')->assertOk();
    $this->getJson($this->base.'/e-invoices')->assertForbidden();
    $this->getJson($this->base.'/portal-logins')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.service', 'eway');
    onPlan('elite');
    $this->getJson($this->base.'/e-invoices')->assertOk();
    $this->getJson($this->base.'/reports/gstr-2b')->assertOk();
});

it('tells the app what to leave out, never the plan', function () {
    onPlan('premium');
    $response = $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.unavailable', ['e_invoice', 'gst_matching', 'online_sales', 'tally_sync']);
    expect($response->getContent())->not->toMatch('/\bplans?\b|premium/i');
    onPlan('free');
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.unavailable', [...array_keys(Features::ALL), 'portal_logins', 'create_company', 'add_user', 'team']);
    onPlan('premium');
    expect(collect($this->getJson('/api/v1/reports')->json('data'))->pluck('key'))->toContain('gstr-1', 'eway-bill-register')->not->toContain('gstr-2a', 'e-invoice-register');
});

it('limits companies and users', function () {
    onPlan('free');
    $this->postJson('/api/v1/companies', ['name' => 'Second', 'state_id' => $this->state('24'), 'books_begin_date' => '2026-04-01'])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_AVAILABLE')->assertJsonPath('message', DomainException::NOT_AVAILABLE);

    $mobile = 9876543210;
    $add = fn (string $email) => $this->postJson('/api/v1/users', ['name' => 'Staff', 'email' => $email, 'mobile' => (string) ($mobile + ord($email)),
        'account_role_id' => $this->user->account->roles()->value('id'), 'company_ids' => [$this->company->id]]);
    $add('a@example.com')->assertUnprocessable()->assertJsonPath('code', 'NOT_AVAILABLE');
    onPlan('premium');
    $add('a@example.com')->assertCreated();
    $add('b@example.com')->assertCreated();
    $add('c@example.com')->assertUnprocessable();

    // A smaller plan never locks out people who were added before.
    $owner = onPlan('free');
    expect($owner->account->userCount())->toBe(3);
    expect(fn () => app(TeamActions::class)->addUser($owner, ['name' => 'X', 'email' => 'x@example.com', 'mobile' => '9876543210', 'account_role_id' => 1]))
        ->toThrow(DomainException::class, 'Your plan does not allow more users.');
});

it('opens web pages by plan', function () {
    $pages = [
        'eway_bill' => [EwayBillGenerate::class, EwayBillLogin::class, PortalReports::class], 'purchase_pdf' => [PurchaseFromPdf::class], 'xml_transfer' => [ImportSalesXml::class, ExportXml::class],
        'e_invoice' => [EInvoiceGenerate::class, EInvoiceLogin::class], 'online_sales' => [ImportMeesho::class, ImportFlipkart::class], 'tally_sync' => [TallySync::class],
    ];
    $this->user->account->update(['tally_sync' => true]);
    foreach (['free', 'premium', 'elite', 'ultimate'] as $code) {
        $user = onPlanWeb($code);
        foreach ($pages as $feature => $classes) {
            foreach ($classes as $page) {
                expect($page::canAccess())->toBe($user->account->plan->includes($feature), "{$page} on {$code}");
            }
        }
        expect(GstReports::canAccess())->toBeTrue()->and(Access::report('gstr-2a'))->toBe(in_array($code, ['elite', 'ultimate'], true));
    }
    $this->get(ExportXml::getUrl())->assertOk();
    onPlanWeb('free');
    $this->get(ExportXml::getUrl())->assertForbidden();
});

it('shows the plans on the web to the owner', function () {
    onPlanWeb('premium');
    $this->get('/app/'.$this->company->slug.'/plans')->assertOk()
        ->assertSee('Your plan: Premium')->assertSee('₹1,499 a year')->assertSee('Tally sync');
});

it('lets the main admin change a plan and a subscriber\'s plan', function () {
    $this->actingAs(plansAdmin());
    Filament::setCurrentPanel('admin');
    $account = $this->user->account;
    $elite = Plan::query()->where('code', 'elite')->firstOrFail();

    Livewire::test(ListAccounts::class)->callTableAction('changePlan', $account, ['plan_id' => $elite->id])->assertHasNoTableActionErrors();
    expect($account->fresh()->plan_id)->toBe($elite->id)
        ->and(Subscription::query()->where('account_id', $account->id)->orderBy('id')->pluck('status')->all())->toBe(['ended', 'active'])
        ->and($account->fresh()->subscription->plan_id)->toBe($elite->id);

    Livewire::test(ManagePlans::class)->callTableAction('edit', $elite, ['price' => '3999', 'limits' => ['max_companies' => '', 'max_users' => '4', 'features' => ['e_invoice']]])->assertHasNoTableActionErrors();
    expect($elite->fresh()->limits)->toEqual(['max_companies' => null, 'max_users' => 4, 'features' => ['e_invoice']])->and($elite->fresh()->priceText())->toBe('₹3,999 a year');

    $ultimate = Plan::query()->where('code', 'ultimate')->firstOrFail();
    Livewire::test(ManagePlans::class)->callTableAction('edit', $ultimate, ['price' => '5999'])->assertHasNoTableActionErrors();
    expect($ultimate->fresh()->limits['features'])->toBe(['*']);
});

it('lets nobody else change a subscriber\'s plan', function () {
    $group = plansAdmin();
    $group->forceFill(['admin_role' => 'group'])->save();

    app(SubscriberAdmin::class)->setPlan($group, $this->user->account, Plan::query()->where('code', 'elite')->firstOrFail());
})->throws(DomainException::class);

it('gives a group admin a plan that their subscribers share', function () {
    $admin = plansAdmin();
    $service = app(SubscriberAdmin::class);
    $partner = Plan::query()->where('code', 'partner')->firstOrFail();
    $partner->update(['limits' => ['max_subscribers' => 2] + $partner->limits]);
    $group = $service->createGroupAdmin($admin, ['name' => 'CA Mehta', 'email' => 'ca@example.com', 'password' => 'password123']);
    expect($group->adminPlan->code)->toBe('partner');

    $first = $service->create($group, ['name' => 'A', 'business_name' => 'A Traders', 'email' => 'a@example.com', 'password' => 'password123', 'plan_id' => Plan::query()->where('code', 'ultimate')->value('id')]);
    expect($first->plan->code)->toBe('partner')->and($first->plan->includes('e_invoice'))->toBeTrue()->and($first->plan->includes('tally_sync'))->toBeFalse();

    // A business with a plan of its own keeps it when it is moved to a group admin; a Basic one gets the group plan.
    onPlan('elite');
    $service->assignAdmin($admin, $this->user->account->fresh(), $group->id);
    expect($this->user->account->fresh()->plan->code)->toBe('elite');

    // Full: refused on the web with the reason, in the app without a word about plans.
    $new = ['name' => 'C', 'business_name' => 'C Traders', 'email' => 'c@example.com', 'password' => 'password123'];
    expect(fn () => $service->create($group->fresh(), $new))->toThrow(DomainException::class, 'The Partner plan allows 2 subscribers, and CA Mehta has them already.');
    app('auth')->forgetGuards();
    Sanctum::actingAs($group->fresh());
    $refused = $this->postJson('/api/v1/admin/accounts', $new)->assertUnprocessable()->assertJsonPath('code', 'NOT_AVAILABLE');
    expect($refused->getContent())->not->toMatch('/plan|partner/i');
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.unavailable', ['add_subscriber']);

    // Another group plan moves the subscribers that share it, and leaving the group ends it.
    $big = Plan::query()->create(['code' => 'partner-plus', 'name' => 'Partner Plus', 'audience' => Plan::GROUP_ADMIN, 'limits' => ['max_subscribers' => null, 'features' => ['*']]]);
    $service->updateGroupAdmin($admin, $group->fresh(), ['admin_plan_id' => $big->id]);
    expect($first->fresh()->plan->code)->toBe('partner-plus')->and($this->user->account->fresh()->plan->code)->toBe('elite');
    $service->assignAdmin($admin, $first->fresh(), null);
    expect($first->fresh()->plan->code)->toBe('free');
});

it('shows group admin plans apart from the others', function () {
    onPlanWeb('free');
    $this->get('/app/'.$this->company->slug.'/plans')->assertOk()->assertSee('Partner: for accountants')->assertSee('₹14,999 a year for up to 25 businesses');
    expect(Plan::options(Plan::SUBSCRIBER))->not->toContain('Partner')->and(Plan::options(Plan::GROUP_ADMIN))->toContain('Partner')->toHaveCount(1);
});
