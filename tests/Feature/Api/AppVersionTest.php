<?php

declare(strict_types=1);

use App\Models\AppVersion;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/** Force update (T-123). */
it('reports update required for a marked version and blocks its API calls with 426', function () {
    AppVersion::query()->create(['platform' => 'android', 'version' => '1.0.0', 'update_required' => true]);
    AppVersion::query()->create(['platform' => 'android', 'version' => '1.1.0', 'update_required' => false]);

    $this->getJson('/api/v1/app/version-check?platform=android&version='.urlencode('1.0.0+3'))
        ->assertOk()->assertJsonPath('data.update_required', true)->assertJsonPath('data.latest_version', '1.1.0')
        ->assertJsonPath('data.store_url', config('billing.app.store_urls.android'));
    $this->getJson('/api/v1/app/version-check?platform=android&version=1.1.0')->assertOk()->assertJsonPath('data.update_required', false);
    $this->getJson('/api/v1/app/version-check?platform=android&version=9.9.9')->assertOk()->assertJsonPath('data.update_required', false);

    $old = ['X-App-Platform' => 'android', 'X-App-Version' => '1.0.0'];
    $this->getJson('/api/v1/gst-rates', $old)->assertStatus(426)->assertJsonPath('code', 'UPDATE_REQUIRED');
    $this->postJson('/api/v1/auth/login', ['email' => 'a@b.c', 'password' => 'x', 'device_name' => 't'], $old)->assertStatus(426);
    $this->getJson('/api/v1/gst-rates', ['X-App-Platform' => 'android', 'X-App-Version' => '1.1.0'])->assertOk();
    $this->getJson('/api/v1/gst-rates')->assertOk();
});

it('lets platform admins manage app versions even from a blocked app version', function () {
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'Admin#1234']);
    $admin->forceFill(['is_platform_admin' => true, 'email_verified_at' => now()])->save();
    Sanctum::actingAs($admin);
    $old = ['X-App-Platform' => 'android', 'X-App-Version' => '1.0.0'];

    $id = $this->postJson('/api/v1/admin/app-versions', ['platform' => 'android', 'version' => '1.0.0', 'update_required' => true], $old)
        ->assertCreated()->assertJsonPath('data.update_required', true)->json('data.id');
    $this->postJson('/api/v1/admin/app-versions', ['platform' => 'android', 'version' => '1.0.0'], $old)->assertStatus(422);
    $this->getJson('/api/v1/admin/app-versions', $old)->assertOk()->assertJsonPath('data.0.version', '1.0.0');
    $this->putJson("/api/v1/admin/app-versions/{$id}", ['update_required' => false], $old)->assertOk()->assertJsonPath('data.update_required', false);
    $this->deleteJson("/api/v1/admin/app-versions/{$id}", [], $old)->assertNoContent();
});

it('forbids app version admin for subscribers', function () {
    Sanctum::actingAs($this->makeUser());
    $this->getJson('/api/v1/admin/app-versions')->assertForbidden();
});
