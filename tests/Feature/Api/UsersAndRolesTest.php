<?php

declare(strict_types=1);

use App\Actions\Account\TeamActions;
use App\Domain\Access\ApiPermissions;
use App\Domain\Access\PanelPages;
use App\Domain\Access\Permissions;
use App\Domain\Accounting\AuditTrail;
use App\Domain\Reports\ReportRegistry;
use App\Domain\Saas\Features;
use App\Domain\Saas\SubscriberAdmin;
use App\Enums\VoucherType;
use App\Filament\App\Resources\Clients\Pages\EditClient;
use App\Filament\App\Resources\Roles\Pages\ManageRoles;
use App\Filament\App\Resources\SalesInvoices\Pages\EditSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Filament\App\Resources\Users\Pages\ManageUsers;
use App\Http\Controllers\Web\ImpersonationController;
use App\Models\AccountMember;
use App\Models\AccountRole;
use App\Models\Export;
use App\Models\Plan;
use App\Models\User;
use App\Models\Voucher;
use App\Notifications\AddedToBusinessNotification;
use App\Notifications\LoginDetailsNotification;
use App\Support\Tenancy\CurrentCompany;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** T-201: users with roles, on the API and the web panel (module 30). */
beforeEach(function () {
    $this->owner = $this->makeUser('owner@example.com');
    $this->company = $this->makeCompany($this->owner);
    $this->base = '/api/v1/companies/'.$this->company->id;
    $this->client = $this->party('Ravi Stores');
    $this->item = $this->product('Soap', '18', '100', '50');
    $this->bill = $this->voucher(VoucherType::Sales, ['date' => '2026-12-01', 'party_ledger_id' => $this->client->id, 'items' => [['product_id' => $this->item->id, 'qty' => '1', 'rate' => '100', 'gst_rate' => '18']]]);
});

/** @param array<string, list<string>>|string $permissions own list, or the name of a starting role */
function staff(array|string $permissions, string $email = 'staff@example.com', ?array $companies = null): User
{
    $t = test();
    $role = is_string($permissions)
        ? $t->owner->account->roles()->where('name', $permissions)->firstOrFail()
        : app(TeamActions::class)->saveRole($t->owner, ['name' => 'Test '.$email, 'permissions' => $permissions]);

    return addStaff($t->owner, $role->id, $companies ?? [$t->company->id], $email);
}

/** @param list<int> $companies */
function addStaff(User $owner, int $role, array $companies, string $email = 'staff@example.com'): User
{
    $open = app(CurrentCompany::class)->get();
    app(CurrentCompany::class)->set(null);
    $member = app(TeamActions::class)->addUser($owner, ['name' => 'Staff', 'email' => $email, 'mobile' => '9'.str_pad((string) (crc32($email) % 1000000000), 9, '0', STR_PAD_LEFT), 'account_role_id' => $role, 'company_ids' => $companies]);
    $member->user->forceFill(['password' => 'password123'])->save();
    app(CurrentCompany::class)->set($open);

    return $member->user->fresh();
}

function memberOf(User $user): AccountMember
{
    return AccountMember::query()->where('user_id', $user->id)->firstOrFail();
}

function asApi(User $user): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($user);
}

function asPanel(User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel('app');
    Filament::setTenant(test()->company);
    app(CurrentCompany::class)->set(test()->company);
}

function billBody(): array
{
    return ['date' => '2026-12-02', 'party_ledger_id' => test()->client->id, 'items' => [['product_id' => test()->item->id, 'qty' => '1', 'rate' => '100', 'gst_rate' => '18']]];
}

it('gives every company API route a permission', function () {
    $missing = [];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/companies/{company}')) {
            continue;
        }
        expect($route->gatherMiddleware())->toContain('role');
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            // These three look at the record, tested below.
            if (preg_match('#(vouchers/\{voucher\}|share-links/|reports/\{key\})#', $route->uri())) {
                continue;
            }
            if (ApiPermissions::ofRoute($route, $method) === null) {
                $missing[] = $method.' '.$route->uri();
            }
        }
    }
    expect($missing)->toBe([], 'Add these routes to App\Domain\Access\ApiPermissions');
});

it('gives every report and every company page of the web panel a permission', function () {
    foreach (array_keys(ReportRegistry::catalogue()) as $key) {
        expect(Permissions::report($key))->not->toBe(Permissions::OWNER, $key);
    }
    $undecided = [];
    foreach (Route::getRoutes() as $route) {
        $uses = $route->getAction('uses');
        if (str_starts_with((string) $route->getName(), 'filament.app.') && str_contains($route->uri(), '{tenant') && is_string($uses) && ! PanelPages::decided(explode('@', $uses)[0])) {
            $undecided[] = $uses;
        }
    }
    expect(array_diff($undecided, ['Filament\Http\Controllers\RedirectToTenantController@__invoke', 'Filament\Http\Controllers\RedirectToTenantController']))
        ->toBe([], 'Use LimitedPage or LimitedResource on these pages');
});

it('names only permissions that exist', function () {
    $valid = [Permissions::ANY, Permissions::OWNER, Permissions::LOOKUP];
    foreach (Permissions::AREAS as $area => $a) {
        foreach ($a['actions'] as $x) {
            $valid[] = $area.'.'.$x;
        }
    }
    $used = array_merge(...array_map(fn (string $p) => explode('|', $p), array_values((new ReflectionClassConstant(ApiPermissions::class, 'ROUTES'))->getValue())));
    foreach (Filament::getPanel('app')->getPages() as $page) {
        if (method_exists($page, 'roleNeeds')) {
            array_push($used, ...explode('|', $page::roleNeeds()));
        }
    }
    foreach (Permissions::defaults() as $permissions) {
        expect(Permissions::clean($permissions))->toBe($permissions);
    }
    expect(array_values(array_diff(array_unique($used), $valid)))->toBe([]);
});

it('starts every account with an owner and four roles', function () {
    expect($this->owner->isOwner())->toBeTrue()
        ->and($this->owner->account->roles()->orderBy('name')->pluck('name')->all())->toBe(['Accountant', 'Billing operator', 'Manager', 'View only']);
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.is_owner', true)->assertJsonPath('data.role', null)
        ->assertJsonPath('data.permissions.sales', ['view', 'create', 'edit', 'delete']);
});

it('lets the owner add, change, turn off and remove users over the API', function () {
    Notification::fake();
    Sanctum::actingAs($this->owner);
    $role = $this->owner->account->roles()->where('name', 'Billing operator')->first();
    $id = $this->postJson('/api/v1/users', ['name' => 'Meena', 'email' => 'Meena@example.com', 'mobile' => '9876543210', 'account_role_id' => $role->id, 'company_ids' => [$this->company->id]])
        ->assertCreated()->assertJsonPath('data.role.name', 'Billing operator')->assertJsonPath('data.is_owner', false)->json('data.id');
    $user = User::query()->findOrFail($id);
    Notification::assertSentTo($user, LoginDetailsNotification::class, function (LoginDetailsNotification $n) use ($user): bool {
        $mail = (string) $n->toMail($user)->render();

        return Hash::check($n->password, $user->password) && $n->companies === ['ABC Traders'] && $n->business === 'Biz'
            && str_contains($mail, $n->password) && str_contains($mail, 'meena@example.com');
    });
    foreach ([['mobile' => null], ['mobile' => '12345'], []] as $wrong) {
        $this->postJson('/api/v1/users', $wrong + ['name' => 'No', 'email' => 'no@example.com', 'account_role_id' => $role->id, 'company_ids' => [$this->company->id]])->assertStatus(422)->assertJsonValidationErrors('mobile');
    }
    $again = ['name' => 'Again', 'email' => 'meena@example.com', 'mobile' => '9876543211', 'account_role_id' => $role->id, 'company_ids' => [$this->company->id]];
    $this->postJson('/api/v1/users', $again)->assertStatus(422)->assertJsonValidationErrors('email');
    $this->postJson('/api/v1/users', ['email' => 'owner@example.com'] + $again)->assertStatus(422)->assertJsonValidationErrors('email');
    // A new login needs a mobile number of its own.
    $this->postJson('/api/v1/users', ['email' => 'new@example.com', 'mobile' => '9876543210'] + $again)->assertStatus(422)->assertJsonValidationErrors('mobile');
    $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('meta.totals.count', 2)->assertJsonPath('data.0.is_owner', true);

    $this->putJson('/api/v1/users/'.$id, ['is_active' => false, 'name' => 'Meena Shah'])->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.name', 'Meena Shah');
    // Their own profile is theirs.
    expect($user->refresh()->name)->toBe('Meena');
    $this->deleteJson('/api/v1/users/'.$id)->assertNoContent();
    $this->getJson('/api/v1/users')->assertJsonPath('meta.totals.count', 1);
    // Added once more, they keep their login.
    $this->postJson('/api/v1/users', $again)->assertCreated()->assertJsonPath('data.id', $id);
    Notification::assertSentToTimes($user, LoginDetailsNotification::class, 1);
    Notification::assertSentTo($user, AddedToBusinessNotification::class);
});

it('lets one login work for several subscribers, with a role in each', function () {
    Notification::fake();
    $other = $this->makeUser('other@example.com');
    $other->account->update(['name' => 'Other Biz']);
    $theirs = $this->makeCompany($other, attrs: ['name' => 'Other Traders']);
    $hidden = $this->makeCompany($other, attrs: ['name' => 'Secret Traders']);
    app(CurrentCompany::class)->set(null);
    $role = fn (User $owner, string $name): int => (int) $owner->account->roles()->where('name', $name)->value('id');

    // The owner of one business works for another, and a clerk works for both.
    addStaff($other, $role($other, 'View only'), [$theirs->id], 'owner@example.com');
    Notification::assertSentTo($this->owner, AddedToBusinessNotification::class, fn (AddedToBusinessNotification $n): bool => $n->business === 'Other Biz' && $n->companies === ['Other Traders']
        && str_contains((string) $n->toMail($this->owner)->render(), 'Other Traders'));
    Notification::assertNotSentTo($this->owner, LoginDetailsNotification::class);
    $clerk = staff('Billing operator');
    $clerk = addStaff($other, $role($other, 'Accountant'), [$theirs->id]);

    asApi($this->owner->fresh());
    $list = collect($this->getJson('/api/v1/companies')->assertOk()->assertJsonCount(2, 'data')->json('data'))->keyBy('name');
    expect($list['ABC Traders']['access']['is_owner'])->toBeTrue()->and($list['ABC Traders']['business_name'])->toBe('Biz')
        ->and($list['Other Traders']['access']['is_owner'])->toBeFalse()->and($list['Other Traders']['access']['role']['name'])->toBe('View only')
        ->and($list['Other Traders']['business_name'])->toBe('Other Biz');
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.is_owner', true)->assertJsonPath('data.business_name', 'Biz');
    $base = '/api/v1/companies/'.$theirs->id;
    $this->getJson($base.'/sales-invoices')->assertOk();
    foreach ([['post', '/sales-invoices'], ['put', '/settings'], ['delete', '/'], ['post', '/restores'], ['delete', '/month-locks/2026-11']] as [$method, $path]) {
        $this->json($method, $base.$path)->assertStatus(403)->assertJsonPath('code', 'ROLE_FORBIDDEN');
    }
    $this->getJson("/api/v1/companies/{$hidden->id}")->assertNotFound()->assertJsonPath('code', 'COMPANY_NOT_FOUND');
    $this->getJson('/api/v1/companies/999999')->assertNotFound()->assertJsonPath('code', 'COMPANY_NOT_FOUND');
    // Their own business is not touched by the role elsewhere.
    $this->deleteJson($this->base.'/month-locks/2026-11')->assertOk();

    asApi($clerk);
    $this->getJson('/api/v1/companies')->assertJsonCount(2, 'data');
    $this->getJson($this->base.'/purchases')->assertStatus(403);
    $this->getJson($base.'/purchases')->assertOk();

    // One owner sees and changes only their own part.
    app(CurrentCompany::class)->set(null);
    asApi($other->fresh());
    $this->getJson('/api/v1/users')->assertJsonPath('meta.totals.count', 3)->assertDontSee('ABC Traders');
    $this->putJson('/api/v1/users/'.$clerk->id, ['is_active' => false])->assertOk();
    asApi($clerk->fresh());
    $this->getJson($base.'/purchases')->assertNotFound();
    $this->getJson($this->base.'/sales-invoices')->assertOk();

    // A suspended subscriber is closed to its users, who keep the other one.
    $this->owner->account->update(['status' => 'suspended']);
    asApi($clerk->fresh());
    $this->getJson('/api/v1/companies')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($this->base.'/sales-invoices')->assertNotFound();
});

it('takes the plan of the subscriber whose company is open', function () {
    $other = $this->makeUser('other@example.com');
    $theirs = $this->makeCompany($other);
    addStaff($other, (int) $other->account->roles()->where('name', 'Manager')->value('id'), [$theirs->id], 'owner@example.com');
    $basic = Plan::query()->create(['name' => 'Small', 'code' => 'small-test', 'limits' => ['features' => []], 'price' => 0, 'is_active' => true]);
    $this->owner->account->update(['plan_id' => $basic->id]);
    $big = Plan::query()->create(['name' => 'Big', 'code' => 'big-test', 'limits' => ['features' => array_keys(Features::ALL)], 'price' => 0, 'is_active' => true]);
    $other->account->update(['plan_id' => $big->id]);
    asApi($this->owner->fresh());
    $list = collect($this->getJson('/api/v1/companies')->json('data'))->keyBy('id');
    expect($list[$this->company->id]['access']['unavailable'])->toContain('gst_matching')->and($list[$theirs->id]['access']['unavailable'])->not->toContain('gst_matching');
    $this->getJson($this->base.'/reports/gstr-2b?from=2026-12-01&to=2026-12-31')->assertStatus(403);
    $this->getJson("/api/v1/companies/{$theirs->id}/reports/gstr-2b?from=2026-12-01&to=2026-12-31")->assertOk();
});

it('shows an admin only the subscriber they opened, not where else its owner works', function () {
    $other = $this->makeUser('other@example.com');
    $theirs = $this->makeCompany($other);
    addStaff($other, (int) $other->account->roles()->value('id'), [$theirs->id], 'owner@example.com');
    $admin = $this->makeUser('admin@example.com');
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => 'group', 'account_id' => null, 'is_owner' => false])->save();
    $this->owner->account->update(['admin_id' => $admin->id]);
    app(CurrentCompany::class)->set(null);
    $token = app(SubscriberAdmin::class)->issueImpersonationToken($admin, $this->owner->account->fresh())['token'];
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/companies')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->company->id);
    $this->withToken($token)->getJson("/api/v1/companies/{$theirs->id}/sales-invoices")->assertNotFound();

    app('auth')->forgetGuards();
    app(CurrentCompany::class)->set(null);
    $this->flushHeaders()->actingAs($this->owner->fresh(), 'web')->withSession([ImpersonationController::SESSION_KEY => $admin->id]);
    $this->get('/app')->assertRedirect('/app/'.$this->company->slug);
    $this->get('/app/'.$theirs->slug)->assertNotFound();
});

it('keeps the owner and other accounts out of reach', function () {
    $other = $this->makeUser('other@example.com');
    $theirs = $other->account->roles()->first();
    Sanctum::actingAs($this->owner);
    $this->putJson('/api/v1/users/'.$this->owner->id, ['is_active' => false])->assertNotFound();
    $this->deleteJson('/api/v1/users/'.$this->owner->id)->assertNotFound();
    $this->putJson('/api/v1/users/'.$other->id, ['name' => 'X'])->assertNotFound();
    $this->deleteJson('/api/v1/users/'.$other->id)->assertNotFound();
    $this->putJson('/api/v1/roles/'.$theirs->id, ['name' => 'X'])->assertNotFound();
    $this->deleteJson('/api/v1/roles/'.$theirs->id)->assertNotFound();
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'mobile' => '9876543210', 'account_role_id' => $theirs->id])->assertStatus(422)->assertJsonValidationErrors('account_role_id');
    expect($this->owner->refresh()->is_active)->toBeTrue();
});

it('saves roles, adds View by itself and refuses to delete a role in use', function () {
    Sanctum::actingAs($this->owner);
    $id = $this->postJson('/api/v1/roles', ['name' => 'Counter', 'permissions' => ['sales' => ['create'], 'nonsense' => ['view'], 'receipts' => ['fly']]])
        ->assertCreated()->assertJsonPath('data.permissions', ['sales' => ['view', 'create']])->json('data.id');
    $this->postJson('/api/v1/roles', ['name' => 'Counter', 'permissions' => ['sales' => ['view']]])->assertStatus(422);
    $this->postJson('/api/v1/roles', ['name' => 'Empty', 'permissions' => ['sales' => []]])->assertStatus(422);
    $user = app(TeamActions::class)->addUser($this->owner, ['name' => 'A', 'email' => 'a@example.com', 'mobile' => '9876543210', 'account_role_id' => $id, 'company_ids' => [$this->company->id]]);
    $this->getJson('/api/v1/roles')->assertOk()->assertJsonCount(count(Permissions::AREAS), 'meta.areas');
    $this->deleteJson('/api/v1/roles/'.$id)->assertStatus(422)->assertJsonPath('code', 'ROLE_IN_USE');
    app(TeamActions::class)->removeUser($this->owner, $user);
    $this->deleteJson('/api/v1/roles/'.$id)->assertNoContent();
});

it('holds a billing operator to billing on the API', function () {
    asApi(staff('Billing operator'));
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.is_owner', false)->assertJsonPath('data.role.name', 'Billing operator')
        ->assertJsonPath('data.permissions.sales', ['view', 'create', 'edit'])->assertJsonMissingPath('data.permissions.purchases');
    $this->getJson('/api/v1/companies')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($this->base.'/settings')->assertOk();
    $this->getJson($this->base.'/clients')->assertOk()->assertJsonPath('data.0.balance_type', 'Dr');
    $id = $this->postJson($this->base.'/sales-invoices', billBody())->assertCreated()->json('data.id');
    $this->putJson($this->base.'/sales-invoices/'.$id, billBody())->assertOk();
    $this->getJson($this->base.'/vouchers/'.$id)->assertOk();
    $this->postJson($this->base.'/sales-invoices/'.$id.'/share-link')->assertCreated();

    $no = [
        ['delete', "/sales-invoices/{$id}"], ['delete', "/vouchers/{$id}"], ['post', "/sales-invoices/{$id}/cancel"],
        ['get', '/purchases'], ['post', '/purchases'], ['post', '/purchases/from-pdf'], ['post', '/journals'], ['get', '/payments'],
        ['post', '/products'], ['delete', '/clients/'.$this->client->id], ['delete', '/ledgers/'.$this->client->id], ['post', '/ledgers'],
        ['get', '/dashboard'], ['get', '/reports/profit-loss'], ['get', '/reports/sales-register'], ['get', '/reports/ledger'],
        ['put', '/'], ['delete', '/'], ['put', '/settings'], ['post', '/month-locks'], ['delete', '/month-locks/2026-11'],
        ['post', '/imports'], ['post', '/backup-export'], ['get', '/exports/tally-sales'], ['post', '/restores'], ['get', '/bank-statements'],
        ['get', '/portal-logins'], ['post', '/voucher-series'], ['post', '/gst-rates'],
    ];
    foreach ($no as [$method, $path]) {
        $this->json($method, $this->base.$path)->assertStatus(403)->assertJsonPath('code', 'ROLE_FORBIDDEN');
    }
    foreach ([['get', '/users'], ['post', '/users'], ['get', '/roles'], ['post', '/roles'], ['post', '/companies']] as [$method, $path]) {
        $this->json($method, '/api/v1'.$path)->assertStatus(403);
    }
    $this->postJson('/api/v1/auth/delete-account', ['password' => 'password123'])->assertStatus(403);
    $this->putJson('/api/v1/auth/me', ['business_name' => 'Mine now'])->assertStatus(403);
    expect($this->owner->account->refresh()->deletion_requested_at)->toBeNull()->and(Voucher::query()->find($id))->not->toBeNull();
});

it('shows only the allowed vouchers, reports and balances', function () {
    $this->voucher(VoucherType::Journal, ['date' => '2026-12-03', 'items' => [
        ['ledger_id' => $this->client->id, 'dr_cr' => 'dr', 'amount' => '10'], ['ledger_id' => $this->party('Second')->id, 'dr_cr' => 'cr', 'amount' => '10'],
    ]]);
    $journal = Voucher::query()->where('voucher_type', 'journal')->value('id');
    asApi(staff(['sales' => ['view', 'create'], 'stock_reports' => ['view']]));
    $this->getJson($this->base.'/vouchers')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->bill->id);
    $this->getJson($this->base.'/vouchers/'.$journal)->assertStatus(403);
    $this->getJson($this->base.'/vouchers/'.$journal.'/history')->assertStatus(403);
    // Clients can be picked on a bill, without their balance.
    $this->getJson($this->base.'/clients')->assertOk()->assertJsonPath('data.0.name', 'Ravi Stores')->assertJsonMissingPath('data.0.balance')->assertJsonMissingPath('meta.totals.debit');
    $this->getJson($this->base.'/clients/'.$this->client->id)->assertOk()->assertJsonMissingPath('data.balance');
    $this->getJson($this->base.'/clients/'.$this->client->id.'/history')->assertStatus(403);
    expect(collect($this->getJson('/api/v1/reports')->json('data'))->pluck('key')->sort()->values()->all())->toBe(['stock-category-register', 'stock-current', 'stock-register']);
    $this->getJson($this->base.'/reports/stock-current')->assertOk();
});

it('lets a role lock a month but only the owner unlock it', function () {
    asApi(staff('Manager'));
    $this->postJson($this->base.'/month-locks', ['month' => '2026-11'])->assertOk()->assertJsonPath('meta.can_unlock', false);
    $this->deleteJson($this->base.'/month-locks/2026-11')->assertStatus(403);
    asApi($this->owner);
    $this->deleteJson($this->base.'/month-locks/2026-11')->assertOk()->assertJsonPath('meta.can_unlock', true);
});

it('closes the companies to a user who was turned off', function () {
    $user = staff('Manager');
    memberOf($user)->forceFill(['is_active' => false])->save();
    $token = $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => 'password123', 'device_name' => 'x'])->assertOk()->json('data.token');
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/companies')->assertOk()->assertJsonCount(0, 'data');
    $this->withToken($token)->getJson($this->base.'/sales-invoices')->assertNotFound();
});

it('gives nothing to a user without a role', function () {
    $user = staff('Manager');
    memberOf($user)->forceFill(['account_role_id' => null])->save();
    asApi($user->fresh());
    $this->getJson($this->base.'/sales-invoices')->assertStatus(403);
});

it('opens only the assigned companies on the API', function () {
    $second = $this->makeCompany($this->owner, attrs: ['name' => 'Second Traders']);
    $third = $this->makeCompany($this->owner, attrs: ['name' => 'Third Traders']);
    $strange = $this->makeCompany($this->makeUser('other@example.com'));
    $user = staff('Manager', companies: [$this->company->id, $second->id]);

    asApi($user);
    expect($this->getJson('/api/v1/companies')->assertOk()->json('data.*.id'))->toEqualCanonicalizing([$this->company->id, $second->id]);
    $this->getJson("/api/v1/companies/{$second->id}/sales-invoices")->assertOk();
    $this->getJson("/api/v1/companies/{$third->id}/sales-invoices")->assertNotFound()->assertJsonPath('code', 'COMPANY_NOT_FOUND')->assertDontSee('Third Traders');
    $this->getJson("/api/v1/companies/{$third->id}")->assertNotFound();
    $this->getJson("/api/v1/companies/{$strange->id}")->assertNotFound();
    app(CurrentCompany::class)->set($third);
    $export = Export::query()->forceCreate(['company_id' => $third->id, 'user_id' => $this->owner->id, 'type' => 'backup', 'status' => 'done']);
    $this->getJson('/api/v1/exports/'.$export->id)->assertNotFound();
    expect($export->company_id)->toBe($third->id);

    // In a company they may open, the role decides.
    $export->forceFill(['company_id' => $this->company->id])->save();
    $this->getJson('/api/v1/exports/'.$export->id)->assertOk();
    memberOf($user)->forceFill(['account_role_id' => $this->owner->account->roles()->where('name', 'Billing operator')->value('id')])->save();
    asApi($user->fresh());
    $this->getJson('/api/v1/exports/'.$export->id)->assertStatus(403);

    // The owner opens every company, and changes the choice at any time.
    app(CurrentCompany::class)->set(null);
    asApi($this->owner);
    $this->getJson('/api/v1/companies')->assertJsonCount(3, 'data');
    $this->putJson('/api/v1/users/'.$user->id, ['company_ids' => [$third->id]])->assertOk()->assertJsonPath('data.companies', [['id' => $third->id, 'name' => 'Third Traders']]);
    foreach ([[], [$strange->id], [$this->company->id, $strange->id]] as $wrong) {
        $this->putJson('/api/v1/users/'.$user->id, ['company_ids' => $wrong])->assertStatus(422)->assertJsonValidationErrors('company_ids');
    }
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'mobile' => '9876543210', 'account_role_id' => memberOf($user)->account_role_id])->assertStatus(422)->assertJsonValidationErrors('company_ids');
    // Other changes leave the companies alone.
    $this->putJson('/api/v1/users/'.$user->id, ['name' => 'New name'])->assertOk()->assertJsonCount(1, 'data.companies');
    $changes = collect(AuditTrail::present(memberOf($user)))->flatMap(fn (array $e) => $e['changes'])->firstWhere('field', 'companies');
    expect($changes['to'])->toBe('Third Traders')->and($changes['from'])->toBe('ABC Traders, Second Traders');

    asApi($user->fresh());
    $this->getJson($this->base.'/sales-invoices')->assertNotFound();
    $this->getJson("/api/v1/companies/{$third->id}/sales-invoices")->assertOk();
});

it('opens only the assigned companies on the web', function () {
    $second = $this->makeCompany($this->owner, attrs: ['name' => 'Second Traders']);
    $user = staff('Manager', companies: [$this->company->id]);
    asPanel($user);
    $this->get('/app')->assertRedirect('/app/'.$this->company->slug);
    $this->get('/app/'.$this->company->slug)->assertOk()->assertDontSee('Second Traders');
    $this->get('/app/'.$second->slug)->assertNotFound();
    $this->get("/app/{$second->slug}/reports/profit-loss/export/pdf")->assertNotFound();

    asPanel($this->owner);
    Livewire::test(ManageUsers::class)->mountTableAction('edit', memberOf($user))->assertTableActionDataSet(['company_ids' => [$this->company->id]])
        ->setTableActionData(['company_ids' => []])->callMountedTableAction()->assertHasTableActionErrors(['company_ids'])
        ->setTableActionData(['company_ids' => [$second->id]])->callMountedTableAction()->assertHasNoTableActionErrors();
    expect(memberOf($user)->companies()->pluck('companies.id')->all())->toBe([$second->id]);

    // Several: a list to choose from, with a link to it in the menu.
    memberOf($user)->companies()->sync([$this->company->id, $second->id]);
    test()->actingAs($user->fresh());
    $this->get('/app')->assertOk()->assertSee('Choose a company')->assertSee('Second Traders')->assertSee('/app/'.$second->slug);
    $this->get('/app/'.$second->slug)->assertOk()->assertSee('List of companies');
    app('auth')->forgetGuards();
    Filament::setTenant(null);
    Livewire::test(Login::class)->fillForm(['email' => 'staff@example.com', 'password' => 'password123'])->call('authenticate')->assertRedirect(url('app'));

    // Nothing left to open: a page that says so.
    memberOf($user)->companies()->detach();
    test()->actingAs($user->fresh());
    $this->get('/app')->assertStatus(403)->assertSee('No company to open yet')->assertSee('Log out');
});

it('opens only the allowed pages and menu items on the web', function () {
    $url = '/app/'.$this->company->slug;
    asPanel(staff('Billing operator'));
    $home = $this->get($url)->assertOk()->assertSee('Sales Invoice')->assertSee('Receipt Voucher')->assertSee('Welcome. Open the screens')
        ->assertDontSee('Trial Balance')->assertDontSee('Purchase Invoice')->assertDontSee('Company Backup')->assertDontSee('Month Lock');
    foreach (['Admin Report', 'Financial Report', 'More Reports', 'Stock Report', 'Tools &amp; Utilities'] as $heading) {
        $home->assertDontSee($heading, false);
    }
    foreach (['sales-invoices', 'sales-invoices/create', "sales-invoices/{$this->bill->id}/edit", 'receipts', 'clients', 'products'] as $page) {
        $this->get("{$url}/{$page}")->assertOk();
    }
    foreach (['purchases', 'purchase-from-pdf', 'products/create', 'journals', 'ledgers', 'backup', 'restore', 'month-lock', 'users', 'roles', 'reports/sales', 'reports/final', 'reports/books', 'reports/gst', 'bank-book', 'numbering', 'import-data'] as $page) {
        expect($this->get("{$url}/{$page}")->status())->toBe(403, $page);
    }
    expect($this->get("{$url}/profile")->status())->toBe(404)->and($this->get('/app/new')->status())->toBe(404);
    $this->get("{$url}/vouchers/{$this->bill->id}/pdf")->assertOk();
    $this->get("{$url}/reports/profit-loss/export/pdf")->assertStatus(403);
});

it('hides and blocks web actions the role does not have', function () {
    asPanel(staff('Billing operator'));
    Livewire::test(ListSalesInvoices::class)->assertActionVisible('create')->assertActionHidden('exportTally')->assertActionHidden('importXml');
    Livewire::test(EditSalesInvoice::class, ['record' => $this->bill->id])->assertActionHidden('delete')->assertActionHidden('cancel')->assertActionVisible('duplicate')->assertFormFieldIsEnabled('narration');

    asPanel(staff('View only', 'view@example.com'));
    Livewire::test(EditSalesInvoice::class, ['record' => $this->bill->id])->assertOk()->assertFormFieldIsDisabled('narration')->assertActionHidden('duplicate')
        ->call('save')->assertForbidden();
    Livewire::test(EditClient::class, ['record' => $this->client->id])->assertOk()->assertFormFieldIsDisabled('name')->assertActionHidden('delete')->call('save')->assertForbidden();
});

it('lets the owner manage users and roles on the web', function () {
    Notification::fake();
    asPanel($this->owner);
    $role = $this->owner->account->roles()->where('name', 'Accountant')->first();
    $kiran = ['name' => 'Kiran', 'email' => 'kiran@example.com', 'account_role_id' => $role->id, 'company_ids' => [$this->company->id]];
    Livewire::test(ManageUsers::class)->callAction('create', $kiran)->assertHasActionErrors(['mobile']);
    Livewire::test(ManageUsers::class)->callAction('create', $kiran + ['mobile' => '9876543210'])->assertHasNoActionErrors();
    $user = User::query()->where('email', 'kiran@example.com')->firstOrFail();
    expect($user->account_id)->toBeNull()->and($user->isOwner())->toBeFalse()->and($user->allows('purchases.create'))->toBeTrue()->and($user->allows('company.use'))->toBeFalse();
    Notification::assertSentTo($user, LoginDetailsNotification::class);

    $member = memberOf($user);
    Livewire::test(ManageUsers::class)->assertCanSeeTableRecords([$member])->callTableAction('edit', $member, ['is_active' => false])->assertHasNoTableActionErrors();
    expect($member->refresh()->is_active)->toBeFalse();
    Livewire::test(ManageUsers::class)->callTableAction('remove', $member)->assertCanNotSeeTableRecords([$member]);

    Livewire::test(ManageRoles::class)->callAction('create', ['name' => 'Counter', 'permissions' => ['sales' => ['create']]])->assertHasNoActionErrors();
    $new = AccountRole::query()->where('name', 'Counter')->firstOrFail();
    expect($new->allows('sales', 'view'))->toBeTrue()->and($new->allows('sales', 'edit'))->toBeFalse();
    Livewire::test(ManageRoles::class)->mountTableAction('edit', $new)->assertTableActionDataSet(['permissions.sales' => ['view', 'create']])
        ->setTableActionData(['permissions' => ['sales' => ['view'], 'clients' => ['view']]])->callMountedTableAction()->assertHasNoTableActionErrors();
    expect(Permissions::clean($new->refresh()->permissions))->toBe(['sales' => ['view'], 'clients' => ['view']]);
    Livewire::test(ManageRoles::class)->callTableAction('deleteRole', $new);
    expect(AccountRole::query()->find($new->id))->toBeNull();
});

it('signs an admin in as the owner, not as a user', function () {
    staff('View only');
    $admin = $this->makeUser('admin@example.com');
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => 'super', 'account_id' => null])->save();
    expect(app(SubscriberAdmin::class)->impersonationTarget($this->owner->account, $admin)->id)->toBe($this->owner->id);
});

it('deletes the users and roles with the account', function () {
    $owner = $this->makeUser('leaving@example.com');
    app(CurrentCompany::class)->set(null);
    $team = app(TeamActions::class);
    $role = $owner->account->roles()->firstOrFail();
    foreach (['a@example.com', 'b@example.com'] as $n => $email) {
        $member = $team->addUser($owner, ['name' => 'Staff', 'email' => $email, 'mobile' => '987654321'.$n, 'account_role_id' => $role->id]);
    }
    // One of them works elsewhere too and stays.
    addStaff($this->owner, (int) $this->owner->account->roles()->value('id'), [$this->company->id], 'b@example.com');
    $owner->account->forceFill(['deletion_requested_at' => now()->subDays(60)])->save();
    $this->artisan('billing:purge-deleted-accounts')->assertSuccessful();
    expect(User::query()->whereIn('email', ['leaving@example.com', 'a@example.com'])->count())->toBe(0)->and(AccountRole::query()->where('account_id', $owner->account_id)->count())->toBe(0)
        ->and($member->user->fresh())->not->toBeNull()->and(AccountMember::query()->where('user_id', $member->user_id)->count())->toBe(1);
});
