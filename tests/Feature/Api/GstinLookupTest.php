<?php

declare(strict_types=1);

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstinValidator;
use App\Domain\Gst\Lookup\GstinLookup;
use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Admin\Pages\GstLookup;
use App\Filament\Admin\Resources\Accounts\Pages\ViewAccount;
use App\Filament\App\Resources\Clients\Pages\CreateClient;
use App\Models\PlatformSetting;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Fetch business details from a GST number (T-222). Business data below is made up. */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->gstin = '24ABCDE1234F1Z'.GstinValidator::checksumChar('24ABCDE1234F1Z');
    $this->user = $this->makeUser();
});

function lookupKey(string $provider = 'jamku'): void
{
    PlatformSetting::store(GstinLookup::PROVIDER, $provider);
    PlatformSetting::store(GstinLookup::API_KEY, 'secret-key-1234');
}

/** GST Return Status (Jamku): its real layout, checked live on 24 Dec 2026, with a made-up business. */
function jamkuAnswer(): array
{
    return ['success' => true, 'data' => [
        'legalName' => 'RAMESH TEST PATEL', 'tradeName' => 'SHREE TEST TRADERS', 'registrationType' => 'Regular', 'registrationStatus' => 'Active',
        'cancellationDate' => null, 'pincode' => '395001',
        'principalPlaceOfBusiness' => '12, FIRST FLOOR, TEST ARCADE, RING ROAD, SALABATPURA, Surat, Gujarat, 395001',
    ], 'message' => null, 'error' => null];
}

/** GST Verification API: its real layout, checked live on 24 Dec 2026, with a made-up business. */
function verificationAnswer(): array
{
    return ['data' => [
        'legal_name' => 'RAMESH TEST PATEL', 'trade_name' => 'SHREE TEST TRADERS', 'status' => 'Active', 'type' => 'Regular', 'cancellation_date' => '',
        'place_of_business_principal' => ['address' => [
            'building_name' => 'TEST ARCADE', 'street' => 'RING ROAD', 'location' => 'SALABATPURA', 'door_num' => '12', 'state' => 'Gujarat',
            'floor_num' => 'FIRST FLOOR', 'district' => 'Surat', 'city' => null, 'pin_code' => '395001',
        ], 'nature' => ['Retail Business']],
    ]];
}

function superAdmin(): User
{
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'Admin#1234']);
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => 'super', 'email_verified_at' => now()])->save();

    return $admin;
}

it('fills details from a free service, and asks it only once a week per GSTIN', function (string $provider, string $url, array $answer) {
    lookupKey($provider);
    Http::fake([$url.'*' => Http::response($answer)]);
    Sanctum::actingAs($this->user);

    $this->getJson('/api/v1/tools/fetch-gstin')->assertOk()->assertJsonPath('data.available', true);
    foreach ([strtolower($this->gstin), $this->gstin] as $typed) {
        $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $typed])->assertOk()->assertExactJson(['data' => [
            'gstin' => $this->gstin, 'name' => 'SHREE TEST TRADERS', 'legal_name' => 'RAMESH TEST PATEL', 'trade_name' => 'SHREE TEST TRADERS',
            'status' => 'Active', 'is_active' => true, 'address' => '12, FIRST FLOOR, TEST ARCADE, RING ROAD, SALABATPURA', 'city' => 'Surat',
            'pincode' => '395001', 'state_id' => $this->state('24'), 'pan' => 'ABCDE1234F',
        ]]);
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r->hasHeader('x-rapidapi-key', 'secret-key-1234') && str_contains($r->url(), $this->gstin));
})->with([
    'GST Return Status' => ['jamku', 'gst-return-status.p.rapidapi.com/api/v2/profile/', fn () => jamkuAnswer()],
    'GST Verification API' => ['rapidapi_gst', 'gst-verification-api-get-profile-returns-data.p.rapidapi.com/v1/gstin/', fn () => verificationAnswer()],
]);

it('reads gstinapi.in, whose address comes in parts', function () {
    lookupKey('gstinapi');
    Http::fake(['www.gstinapi.in/*' => Http::response(['success' => true, 'data' => [
        'legal_name' => 'TEST PRIVATE LIMITED', 'trade_name' => null, 'status' => 'Cancelled', 'address' => 'x', 'pincode' => '395010',
        'address_details' => ['building_number' => '1', 'building_name' => 'Test Building', 'floor' => '', 'street' => 'Test Street', 'locality' => 'Test Locality', 'district' => 'Surat', 'city' => null, 'state' => 'Gujarat'],
    ]])]);
    Sanctum::actingAs($this->user);

    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertOk()
        ->assertJsonPath('data.name', 'TEST PRIVATE LIMITED')->assertJsonPath('data.address', '1, Test Building, Test Street, Test Locality')
        ->assertJsonPath('data.city', 'Surat')->assertJsonPath('data.is_active', false);
});

it('says it is off without a key, and never calls out for a mistyped GSTIN', function () {
    Sanctum::actingAs($this->user);
    $this->getJson('/api/v1/tools/fetch-gstin')->assertOk()->assertJsonPath('data.available', false);
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertStatus(422)->assertJsonPath('code', 'GSTIN_LOOKUP_OFF');
    lookupKey();
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => '24ABCDE1234'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    Http::assertNothingSent();
});

it('asks the second service when the first has no details yet', function () {
    lookupKey();
    Http::fake([
        'gst-return-status.p.rapidapi.com/*' => Http::response(['success' => false, 'data' => null, 'error' => ['code' => 'DATA_NOT_READY']], 202),
        'gst-verification-api-get-profile-returns-data.p.rapidapi.com/*' => Http::sequence()->push(verificationAnswer())->push([], 403)->push(['error' => 'Invalid GSTIN Number!'], 422),
    ]);
    Sanctum::actingAs($this->user);
    $fetch = fn () => $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin]);

    $fetch()->assertOk()->assertJsonPath('data.name', 'SHREE TEST TRADERS');
    Cache::flush();
    $fetch()->assertStatus(422)->assertJsonPath('code', 'GSTIN_LOOKUP_NOT_READY');
    $fetch()->assertStatus(422)->assertJsonPath('code', 'GSTIN_NOT_FOUND');
});

it('needs a sign-in', function () {
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertUnauthorized();
});

it('explains each failure', function (int $status, array $body, string $code) {
    lookupKey();
    Http::fake(['*' => Http::response($body, $status)]);
    Sanctum::actingAs($this->user);

    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertStatus(422)->assertJsonPath('code', $code);
})->with([
    'not found' => [404, [], 'GSTIN_NOT_FOUND'],
    'not a real GSTIN' => [422, ['error' => 'Invalid GSTIN Number!'], 'GSTIN_NOT_FOUND'],
    'still collecting' => [202, ['success' => false, 'data' => null, 'error' => ['code' => 'DATA_NOT_READY']], 'GSTIN_LOOKUP_NOT_READY'],
    'service moved' => [404, ['message' => "Endpoint '/x' does not exist"], 'GSTIN_LOOKUP_UNAVAILABLE'],
    'answered without a business' => [200, ['success' => false], 'GSTIN_NOT_FOUND'],
    'bad key' => [401, [], 'GSTIN_LOOKUP_UNAVAILABLE'],
    'allowance used up' => [429, [], 'GSTIN_LOOKUP_UNAVAILABLE'],
    'service down' => [503, [], 'GSTIN_LOOKUP_UNAVAILABLE'],
]);

it('limits how many lookups one subscriber can make in a minute', function () {
    lookupKey();
    Http::fake(['*' => Http::response([], 503)]);
    Sanctum::actingAs($this->user);

    foreach (range(1, 10) as $i) {
        $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertJsonPath('code', 'GSTIN_LOOKUP_UNAVAILABLE');
    }
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertStatus(422)->assertJsonPath('code', 'GSTIN_LOOKUP_LIMIT');
    Sanctum::actingAs($this->makeUser());
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertJsonPath('code', 'GSTIN_LOOKUP_UNAVAILABLE');
});

it('fills the web client form, keeping a firm name already typed', function () {
    lookupKey();
    Http::fake(['*' => Http::response(jamkuAnswer())]);
    $this->actingAs($this->user);
    $company = $this->makeCompany($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($company);

    $fetch = TestAction::make('fetchGstin')->schemaComponent('gstin');
    Livewire::test(CreateClient::class)->fillForm(['gstin' => $this->gstin])->callAction($fetch)
        ->assertSchemaStateSet(['name' => 'SHREE TEST TRADERS', 'city' => 'Surat', 'pincode' => '395001', 'state_id' => $this->state('24'), 'pan' => 'ABCDE1234F']);
    Livewire::test(CreateClient::class)->fillForm(['name' => 'My name', 'gstin' => $this->gstin])->callAction($fetch)
        ->assertSchemaStateSet(['name' => 'My name', 'city' => 'Surat']);
});

it('hides the button on the web form until a key is saved', function () {
    $this->actingAs($this->user);
    $company = $this->makeCompany($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($company);

    Livewire::test(CreateClient::class)->assertSee('GSTIN')->assertDontSee('Fetch details');
});

it('lets the super admin save the key encrypted, without showing it again', function () {
    $this->actingAs(superAdmin());
    Filament::setCurrentPanel('admin');

    Livewire::test(GstLookup::class)->callAction('configure', ['provider' => 'jamku', 'api_key' => ' secret-key-1234 '])
        ->assertHasNoActionErrors()->assertSee('••••1234')->assertDontSee('secret-key');
    expect(PlatformSetting::read(GstinLookup::API_KEY))->toBe('secret-key-1234')
        ->and(DB::table('platform_settings')->where('key', GstinLookup::API_KEY)->value('value'))->not->toContain('secret')
        ->and(DB::table('activity_log')->where('log_name', 'admin')->latest('id')->value('properties'))->not->toContain('secret');

    Livewire::test(GstLookup::class)->callAction('remove');
    expect(app(GstinLookup::class)->hasKey())->toBeFalse();
});

it('lets the super admin turn the lookup off and on for everyone, keeping the key', function () {
    lookupKey();
    Http::fake(['*' => Http::response(jamkuAnswer())]);
    $admin = superAdmin();
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');

    Livewire::test(GstLookup::class)->assertActionHasLabel('toggle', 'Turn off')->callAction('toggle')->assertActionHasLabel('toggle', 'Turn on');
    expect(app(GstinLookup::class)->hasKey())->toBeTrue()
        ->and(app(GstinLookup::class)->fetch($this->gstin, $admin)['name'])->toBe('SHREE TEST TRADERS'); // testing still works

    Sanctum::actingAs($this->user);
    $this->getJson('/api/v1/tools/fetch-gstin')->assertJsonPath('data.available', false);
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertStatus(422)->assertJsonPath('code', 'GSTIN_LOOKUP_OFF');

    $this->actingAs($admin, 'web');
    Livewire::test(GstLookup::class)->callAction('toggle');
    Sanctum::actingAs($this->user);
    $this->getJson('/api/v1/tools/fetch-gstin')->assertJsonPath('data.available', true);
});

it('turns the lookup off for one subscriber only, on the web form and the API', function () {
    lookupKey();
    $other = $this->makeUser();
    $admin = superAdmin();
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');
    Livewire::test(ViewAccount::class, ['record' => $this->user->account_id])->callAction('gstLookup')->assertHasNoActionErrors();
    expect($this->user->account->fresh()->gst_lookup)->toBeFalse()
        ->and(fn () => app(SubscriberAdmin::class)->setGstLookup($this->user, $this->user->account, true))->toThrow(DomainException::class);

    $user = $this->user->fresh();
    Sanctum::actingAs($user);
    $this->getJson('/api/v1/tools/fetch-gstin')->assertJsonPath('data.available', false);
    $this->postJson('/api/v1/tools/fetch-gstin', ['gstin' => $this->gstin])->assertJsonPath('code', 'GSTIN_LOOKUP_OFF');
    Sanctum::actingAs($other->fresh());
    $this->getJson('/api/v1/tools/fetch-gstin')->assertJsonPath('data.available', true);

    foreach ([[$user, false], [$other->fresh(), true]] as [$who, $shown]) {
        $this->actingAs($who, 'web');
        $company = $this->makeCompany($who);
        Filament::setCurrentPanel('app');
        Filament::setTenant($company);
        $page = Livewire::test(CreateClient::class);
        $shown ? $page->assertSee('Fetch details') : $page->assertDontSee('Fetch details');
    }
});

it('keeps group admins and subscribers off the settings page', function () {
    $admin = superAdmin();
    $admin->forceFill(['admin_role' => 'group'])->save();
    $this->actingAs($admin);
    expect(GstLookup::canAccess())->toBeFalse();
    $this->actingAs($this->user);
    expect(GstLookup::canAccess())->toBeFalse();
});
