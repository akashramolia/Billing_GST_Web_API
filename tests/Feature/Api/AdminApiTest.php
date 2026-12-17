<?php

declare(strict_types=1);

use App\Domain\Saas\SubscriberAdmin;
use App\Http\Controllers\Web\ImpersonationController;
use App\Models\Account;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/** Admin API for the app (T-049) and web impersonation (T-047/T-048). */
beforeEach(function () {
    $this->admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'Admin#1234']);
    $this->admin->forceFill(['is_platform_admin' => true, 'email_verified_at' => now()])->save();
    $this->subscriber = $this->makeUser();
});

function adminToken(User $admin): string
{
    return test()->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'Admin#1234', 'device_name' => 't'])
        ->assertOk()->assertJsonPath('data.user.is_platform_admin', true)->json('data.token');
}

it('lets a platform admin without an account log in and read stats, accounts and plans', function () {
    $h = ['Authorization' => 'Bearer '.adminToken($this->admin)];

    $this->getJson('/api/v1/admin/stats', $h)->assertOk()->assertJsonStructure(['data' => ['tiles' => [['key', 'label', 'value']]]]);
    $this->getJson('/api/v1/admin/accounts?search='.urlencode($this->subscriber->email), $h)
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.users_count', 1);
    $this->getJson('/api/v1/admin/accounts/'.$this->subscriber->account_id, $h)
        ->assertOk()->assertJsonStructure(['data' => ['users', 'companies', 'vouchers_count']]);
    $this->getJson('/api/v1/admin/plans', $h)->assertOk()->assertJsonPath('data.0.is_default', true);
});

it('returns 403 on admin routes for subscribers', function () {
    $token = $this->subscriber->createToken('t')->plainTextToken;
    $this->getJson('/api/v1/admin/accounts', ['Authorization' => 'Bearer '.$token])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('creates a subscriber with a verified owner and sends a set-password email', function () {
    Notification::fake();
    $h = ['Authorization' => 'Bearer '.adminToken($this->admin)];

    $this->postJson('/api/v1/admin/accounts', ['name' => 'Ravi', 'business_name' => 'Ravi Traders', 'email' => 'ravi@example.com', 'mobile' => '9876543210'], $h)
        ->assertCreated()->assertJsonPath('data.name', 'Ravi Traders')->assertJsonPath('data.users.0.email', 'ravi@example.com');

    $owner = User::query()->where('email', 'ravi@example.com')->firstOrFail();
    expect($owner->email_verified_at)->not->toBeNull();
    Notification::assertSentTo($owner, ResetPassword::class);
});

it('suspends, blocks impersonation while suspended, and reactivates', function () {
    $h = ['Authorization' => 'Bearer '.adminToken($this->admin)];
    $id = $this->subscriber->account_id;

    $this->postJson("/api/v1/admin/accounts/{$id}/suspend", ['reason' => 'test'], $h)->assertOk()->assertJsonPath('data.status', 'suspended');
    $this->postJson("/api/v1/admin/accounts/{$id}/impersonate", [], $h)->assertStatus(422);
    $this->postJson("/api/v1/admin/accounts/{$id}/reactivate", [], $h)->assertOk()->assertJsonPath('data.status', 'active');
});

it('impersonates with a marked token that cannot reach admin routes and ends it', function () {
    $h = ['Authorization' => 'Bearer '.adminToken($this->admin)];
    $res = $this->postJson('/api/v1/admin/accounts/'.$this->subscriber->account_id.'/impersonate', [], $h)
        ->assertOk()->assertJsonPath('data.user.id', $this->subscriber->id)->assertJsonPath('data.user.impersonator.id', $this->admin->id);
    $imp = ['Authorization' => 'Bearer '.$res->json('data.token')];

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/auth/me', $imp)->assertOk()->assertJsonPath('data.impersonator.name', 'Admin');
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/admin/stats', $imp)->assertForbidden();
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/auth/impersonation/end', [], $imp)->assertOk();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/auth/me', $imp)->assertUnauthorized();
});

it('impersonates, switches and stops on the web', function () {
    $other = $this->makeUser();
    $start = app(SubscriberAdmin::class)->impersonationTarget(Account::query()->findOrFail($this->subscriber->account_id));
    expect($start->id)->toBe($this->subscriber->id);

    $this->actingAs($start)->withSession([ImpersonationController::SESSION_KEY => $this->admin->id])
        ->post('/impersonation/switch', ['account_id' => $other->account_id])->assertRedirect(url('app'));
    expect(auth()->id())->toBe($other->id);

    $this->post('/impersonation/stop')->assertRedirect(url('admin/subscribers'));
    expect(auth()->id())->toBe($this->admin->id);
});

it('refuses web switch without an impersonation session', function () {
    $this->actingAs($this->subscriber)->post('/impersonation/switch', ['account_id' => $this->subscriber->account_id])->assertForbidden();
});

it('lets the platform admin create group admins who manage only their own subscribers (T-04A)', function () {
    Notification::fake();
    $h = ['Authorization' => 'Bearer '.adminToken($this->admin)];
    $this->postJson('/api/v1/admin/admins', ['name' => 'Group', 'email' => 'group@example.com', 'password' => 'Group#1234'], $h)
        ->assertCreated()->assertJsonPath('data.accounts_count', 0);

    $this->app['auth']->forgetGuards();
    $g = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['email' => 'group@example.com', 'password' => 'Group#1234', 'device_name' => 't'])
        ->assertOk()->assertJsonPath('data.user.admin_role', 'group')->json('data.token')];

    $this->app['auth']->forgetGuards();
    $own = $this->postJson('/api/v1/admin/accounts', ['name' => 'Gita', 'business_name' => 'Gita Mart', 'email' => 'gita@example.com', 'password' => 'Gita#1234'], $g)
        ->assertCreated()->assertJsonPath('data.admin.name', 'Group')->json('data.id');

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/admin/accounts', $g)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $own);
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/admin/accounts/'.$this->subscriber->account_id, $g)->assertNotFound();
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/admin/accounts/'.$this->subscriber->account_id.'/impersonate', [], $g)->assertNotFound();
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/admin/accounts/'.$own.'/impersonate', [], $g)->assertOk();
    foreach (['plans', 'app-versions', 'admins'] as $path) {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/admin/'.$path, $g)->assertForbidden();
    }
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/admin/admins', ['name' => 'X', 'email' => 'x@example.com'], $g)->assertForbidden();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/admin/stats', $g)->assertOk()->assertJsonPath('data.tiles.0.value', '1');
});
