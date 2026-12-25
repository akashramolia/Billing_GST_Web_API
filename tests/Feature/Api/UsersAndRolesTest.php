<?php

declare(strict_types=1);

use App\Actions\Account\TeamActions;
use App\Domain\Access\ApiPermissions;
use App\Domain\Access\PanelPages;
use App\Domain\Access\Permissions;
use App\Domain\Accounting\AuditTrail;
use App\Domain\Reports\ReportRegistry;
use App\Domain\Saas\SubscriberAdmin;
use App\Enums\VoucherType;
use App\Filament\App\Resources\Clients\Pages\EditClient;
use App\Filament\App\Resources\Roles\Pages\ManageRoles;
use App\Filament\App\Resources\SalesInvoices\Pages\EditSalesInvoice;
use App\Filament\App\Resources\SalesInvoices\Pages\ListSalesInvoices;
use App\Filament\App\Resources\Users\Pages\ManageUsers;
use App\Models\AccountRole;
use App\Models\Export;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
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

    return app(TeamActions::class)->addUser($t->owner, ['name' => 'Staff', 'email' => $email, 'password' => 'password123', 'account_role_id' => $role->id, 'company_ids' => $companies ?? [$t->company->id]])->fresh();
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
    Notification::assertSentTo($user, ResetPassword::class);
    $this->postJson('/api/v1/users', ['name' => 'Again', 'email' => 'meena@example.com', 'account_role_id' => $role->id])->assertStatus(422)->assertJsonValidationErrors('email');
    $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('meta.totals.count', 2)->assertJsonPath('data.0.is_owner', true);

    $user->createToken('phone');
    $this->putJson('/api/v1/users/'.$id, ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    expect($user->tokens()->count())->toBe(0);
    $this->deleteJson('/api/v1/users/'.$id)->assertNoContent();
    $this->getJson('/api/v1/users')->assertJsonPath('meta.totals.count', 1);
    // The email is free again and the name stays for History.
    expect($user->refresh()->name)->toBe('Meena')->and($user->email)->not->toBe('meena@example.com');
    $this->postJson('/api/v1/users', ['name' => 'Meena 2', 'email' => 'meena@example.com', 'password' => 'password123', 'account_role_id' => $role->id, 'company_ids' => [$this->company->id]])->assertCreated();
});

it('keeps the owner and other accounts out of reach', function () {
    $other = $this->makeUser('other@example.com');
    $theirs = $other->account->roles()->first();
    Sanctum::actingAs($this->owner);
    $this->putJson('/api/v1/users/'.$this->owner->id, ['is_active' => false])->assertStatus(422);
    $this->deleteJson('/api/v1/users/'.$this->owner->id)->assertStatus(422);
    $this->putJson('/api/v1/users/'.$other->id, ['name' => 'X'])->assertNotFound();
    $this->deleteJson('/api/v1/users/'.$other->id)->assertNotFound();
    $this->putJson('/api/v1/roles/'.$theirs->id, ['name' => 'X'])->assertNotFound();
    $this->deleteJson('/api/v1/roles/'.$theirs->id)->assertNotFound();
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'account_role_id' => $theirs->id])->assertStatus(422)->assertJsonValidationErrors('account_role_id');
    expect($this->owner->refresh()->is_active)->toBeTrue();
});

it('saves roles, adds View by itself and refuses to delete a role in use', function () {
    Sanctum::actingAs($this->owner);
    $id = $this->postJson('/api/v1/roles', ['name' => 'Counter', 'permissions' => ['sales' => ['create'], 'nonsense' => ['view'], 'receipts' => ['fly']]])
        ->assertCreated()->assertJsonPath('data.permissions', ['sales' => ['view', 'create']])->json('data.id');
    $this->postJson('/api/v1/roles', ['name' => 'Counter', 'permissions' => ['sales' => ['view']]])->assertStatus(422);
    $this->postJson('/api/v1/roles', ['name' => 'Empty', 'permissions' => ['sales' => []]])->assertStatus(422);
    $user = app(TeamActions::class)->addUser($this->owner, ['name' => 'A', 'email' => 'a@example.com', 'password' => 'password123', 'account_role_id' => $id, 'company_ids' => [$this->company->id]]);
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
    foreach ([['get', '/users'], ['post', '/users'], ['get', '/roles'], ['post', '/roles'], ['post', '/companies'], ['get', '/exports/1']] as [$method, $path]) {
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

it('shuts out a user who was turned off', function () {
    $user = staff('Manager');
    $token = $user->createToken('phone')->plainTextToken;
    $user->forceFill(['is_active' => false])->save();
    $this->postJson('/api/v1/auth/login', ['email' => 'staff@example.com', 'password' => 'password123', 'device_name' => 'x'])->assertStatus(403)->assertJsonPath('code', 'USER_INACTIVE');
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    expect($user->canAccessPanel(Filament::getPanel('app')))->toBeFalse();
});

it('gives nothing to a user without a role', function () {
    $user = staff('Manager');
    $user->forceFill(['account_role_id' => null])->save();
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
    $this->getJson("/api/v1/companies/{$third->id}/sales-invoices")->assertStatus(403)->assertJsonPath('code', 'COMPANY_NOT_ASSIGNED')->assertDontSee('Third Traders');
    $this->getJson("/api/v1/companies/{$third->id}")->assertStatus(403);
    $this->getJson("/api/v1/companies/{$strange->id}")->assertNotFound();
    app(CurrentCompany::class)->set($third);
    $export = Export::query()->forceCreate(['company_id' => $third->id, 'user_id' => $this->owner->id, 'type' => 'backup', 'status' => 'done']);
    $this->getJson('/api/v1/exports/'.$export->id)->assertNotFound();
    expect($export->company_id)->toBe($third->id);

    // The owner opens every company, and changes the choice at any time.
    asApi($this->owner);
    $this->getJson('/api/v1/companies')->assertJsonCount(3, 'data');
    $this->putJson('/api/v1/users/'.$user->id, ['company_ids' => [$third->id]])->assertOk()->assertJsonPath('data.companies', [['id' => $third->id, 'name' => 'Third Traders']]);
    foreach ([[], [$strange->id], [$this->company->id, $strange->id]] as $wrong) {
        $this->putJson('/api/v1/users/'.$user->id, ['company_ids' => $wrong])->assertStatus(422)->assertJsonValidationErrors('company_ids');
    }
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'account_role_id' => $user->account_role_id])->assertStatus(422)->assertJsonValidationErrors('company_ids');
    // Other changes leave the companies alone.
    $this->putJson('/api/v1/users/'.$user->id, ['name' => 'New name'])->assertOk()->assertJsonCount(1, 'data.companies');
    $changes = collect(AuditTrail::present($user))->flatMap(fn (array $e) => $e['changes'])->firstWhere('field', 'companies');
    expect($changes['to'])->toBe('Third Traders')->and($changes['from'])->toBe('ABC Traders, Second Traders');

    asApi($user->fresh());
    $this->getJson($this->base.'/sales-invoices')->assertStatus(403);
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
    Livewire::test(ManageUsers::class)->assertSee('All companies')->mountTableAction('edit', $user)->assertTableActionDataSet(['company_ids' => [$this->company->id]])
        ->setTableActionData(['company_ids' => []])->callMountedTableAction()->assertHasTableActionErrors(['company_ids'])
        ->setTableActionData(['company_ids' => [$second->id]])->callMountedTableAction()->assertHasNoTableActionErrors();
    expect($user->assignedCompanies()->pluck('companies.id')->all())->toBe([$second->id]);

    // Nothing left to open: a page that says so.
    $user->assignedCompanies()->detach();
    test()->actingAs($user->fresh());
    $this->get('/app')->assertStatus(403)->assertSee('No company to open yet')->assertSee('Log out');
});

it('opens only the allowed pages and menu items on the web', function () {
    $url = '/app/'.$this->company->slug;
    asPanel(staff('Billing operator'));
    $home = $this->get($url)->assertOk()->assertSee('Sales invoice')->assertSee('Receipt')->assertSee('Welcome. Open the screens')
        ->assertDontSee('Trial balance')->assertDontSee('Purchase invoice')->assertDontSee('Company backup')->assertDontSee('Month lock');
    foreach (['Admin report', 'Financial report', 'Rate-wise reports', 'Stock report'] as $heading) {
        $home->assertDontSee($heading);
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
    Livewire::test(ManageUsers::class)->callAction('create', ['name' => 'Kiran', 'email' => 'kiran@example.com', 'account_role_id' => $role->id, 'company_ids' => [$this->company->id]])->assertHasNoActionErrors();
    $user = User::query()->where('email', 'kiran@example.com')->firstOrFail();
    expect($user->account_id)->toBe($this->owner->account_id)->and($user->isOwner())->toBeFalse()->and($user->allows('purchases.create'))->toBeTrue()->and($user->allows('company.use'))->toBeFalse();
    Notification::assertSentTo($user, ResetPassword::class);

    Livewire::test(ManageUsers::class)->assertCanSeeTableRecords([$this->owner, $user])->assertTableActionHidden('edit', $this->owner)->assertTableActionHidden('remove', $this->owner)
        ->callTableAction('edit', $user, ['is_active' => false])->assertHasNoTableActionErrors();
    expect($user->refresh()->is_active)->toBeFalse();
    Livewire::test(ManageUsers::class)->callTableAction('remove', $user)->assertCanNotSeeTableRecords([$user]);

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
    $team = app(TeamActions::class);
    $role = $owner->account->roles()->firstOrFail();
    foreach (['a@example.com', 'b@example.com'] as $email) {
        $user = $team->addUser($owner, ['name' => 'Staff', 'email' => $email, 'password' => 'password123', 'account_role_id' => $role->id]);
    }
    $team->removeUser($owner, $user);
    $owner->account->forceFill(['deletion_requested_at' => now()->subDays(60)])->save();
    $this->artisan('billing:purge-deleted-accounts')->assertSuccessful();
    expect(User::query()->where('account_id', $owner->account_id)->count())->toBe(0)->and(AccountRole::query()->where('account_id', $owner->account_id)->count())->toBe(0);
});
