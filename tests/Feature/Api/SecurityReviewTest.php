<?php

declare(strict_types=1);

use App\Domain\Exceptions\DomainException;
use App\Filament\App\Pages\PurchaseFromPdf;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\Plan;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Security review, Dec 2026: each test is an attack that worked on a local copy before the fix. */
function plainLogin(string $email, string $deviceName = 'phone'): TestResponse
{
    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password123', 'device_name' => $deviceName]);
}

it('does not let a login name its token like an admin impersonation', function () {
    $owner = $this->makeUser('owner@example.com');
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'Admin#1234']);
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => 'super', 'email_verified_at' => now()])->save();

    plainLogin('owner@example.com', 'impersonation:'.$admin->id)->assertStatus(422)->assertJsonValidationErrors('device_name');

    // A token with that name but no expiry (made before this fix) is not an impersonation either.
    $token = $owner->createToken('impersonation:'.$admin->id)->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.impersonator', null);
});

it('builds reset links from the app URL, not from a forwarded host header', function () {
    Notification::fake();
    $user = $this->makeUser('owner@example.com');

    $this->withHeaders(['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'https'])
        ->postJson('/api/v1/auth/forgot-password', ['email' => 'owner@example.com'])->assertOk();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user): bool {
        return ! str_contains((string) $n->toMail($user)->actionUrl, 'evil.example');
    });
});

it('limits password guesses per email, whatever X-Forwarded-For says', function () {
    $this->makeUser('owner@example.com');
    RateLimiter::clear('auth');
    $codes = [];
    foreach (range(1, 7) as $i) {
        $codes[] = $this->withHeaders(['X-Forwarded-For' => '10.9.0.'.$i])
            ->postJson('/api/v1/auth/login', ['email' => 'owner@example.com', 'password' => 'wrong', 'device_name' => 't'])->status();
    }
    expect($codes)->toContain(429);
});

it('refuses another company\'s ledger as the sales ledger of a bill', function () {
    $victim = $this->makeUser();
    $victimCompany = $this->makeCompany($victim);
    $victimSales = Ledger::query()->where('system_key', 'sales')->firstOrFail();

    $intruder = $this->makeUser();
    $company = $this->makeCompany($intruder, attrs: ['settings' => ['allow_negative_stock' => true]]);
    $party = $this->party('Mine');
    $product = $this->product('Mine P', '18', '10', '5');
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($intruder);

    $this->postJson('/api/v1/companies/'.$company->id.'/sales-invoices', [
        'date' => '2026-12-12', 'party_ledger_id' => $party->id, 'sales_ledger_id' => $victimSales->id,
        'items' => [['product_id' => $product->id, 'qty' => '1', 'rate' => '100']],
    ])->assertStatus(422);
    expect(LedgerEntry::withoutGlobalScopes()->where('ledger_id', $victimSales->id)->where('company_id', $company->id)->exists())->toBeFalse()
        ->and($victimSales->company_id)->toBe($victimCompany->id);
});

it('refuses another company\'s category as a parent, and loops', function () {
    $victim = $this->makeUser();
    $this->makeCompany($victim);
    $secret = ProductCategory::query()->create(['name' => 'Victim category']);

    $intruder = $this->makeUser();
    $company = $this->makeCompany($intruder);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($intruder);
    $base = '/api/v1/companies/'.$company->id.'/categories';

    $this->postJson($base, ['name' => 'probe', 'parent_id' => $secret->id])->assertStatus(422);
    $a = $this->postJson($base, ['name' => 'A'])->assertCreated()->json('data.id');
    $b = $this->postJson($base, ['name' => 'B', 'parent_id' => $a])->assertCreated()->json('data.id');
    $this->putJson($base.'/'.$a, ['name' => 'A', 'parent_id' => $a])->assertStatus(422);
    $this->putJson($base.'/'.$a, ['name' => 'A', 'parent_id' => $b])->assertStatus(422);
});

it('stops app tokens that were not used for 90 days', function () {
    $user = $this->makeUser('owner@example.com');
    $plain = $user->createToken('phone')->plainTextToken;
    $user->tokens()->update(['last_used_at' => now()->subDays(91)]);

    $this->withToken($plain)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('does not let a tampered upload path reach other files on the private disk', function () {
    $user = $this->makeUser('owner@example.com');
    $company = $this->makeCompany($user);
    $user->account->update(['plan_id' => Plan::query()->where('code', 'ultimate')->value('id')]);
    Storage::disk('local')->put('billing/canary.txt', 'x');
    app('auth')->shouldUse('web');
    $this->actingAs($user->fresh(), 'web');
    Filament::setCurrentPanel('app');
    Filament::setTenant($company->fresh());

    try {
        Livewire::test(PurchaseFromPdf::class)->set('data.file', ['a' => 'billing/canary.txt'])->call('readPdf');
    } catch (DomainException) {
        // Refused: expected.
    }

    expect(Storage::disk('local')->exists('billing/canary.txt'))->toBeTrue();
    Storage::disk('local')->delete('billing/canary.txt');
});

it('answers an unknown voucher type with 422, not a server error', function () {
    $user = $this->makeUser();
    $company = $this->makeCompany($user);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/companies/'.$company->id.'/vouchers?type=bogus')->assertStatus(422);
});
