<?php

declare(strict_types=1);

use App\Filament\App\Pages\Auth\Register;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use App\Notifications\NewSignupNotification;
use App\Notifications\PasswordChangedNotification;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/** Module 01/02: change password, forgot/reset password, and the sign-up email to the platform admins. */
beforeEach(function () {
    Notification::fake();
    $this->super = User::query()->create(['name' => 'Super', 'email' => 'super@example.com', 'password' => 'Admin#1234']);
    $this->super->forceFill(['is_platform_admin' => true, 'admin_role' => 'super', 'email_verified_at' => now()])->save();
    $this->group = User::query()->create(['name' => 'Group', 'email' => 'group@example.com', 'password' => 'Admin#1234']);
    $this->group->forceFill(['is_platform_admin' => true, 'admin_role' => 'group', 'email_verified_at' => now()])->save();
});

it('emails the super admins with the new user details when someone signs up in the app', function () {
    $this->withHeaders(['X-App-Platform' => 'android', 'X-App-Version' => '0.1.0'])->postJson('/api/v1/auth/register', [
        'name' => 'Ravi Shah', 'business_name' => 'Shah Traders', 'email' => 'ravi@example.com', 'mobile' => '9876543210',
        'password' => 'Secret#123', 'password_confirmation' => 'Secret#123', 'device_name' => 'Pixel',
    ])->assertCreated();

    Notification::assertSentTo($this->super, NewSignupNotification::class, function (NewSignupNotification $n): bool {
        $mail = $n->toMail($this->super);

        return $mail->subject === 'New sign-up: Shah Traders'
            && $n->details['Name'] === 'Ravi Shah'
            && $n->details['Email'] === 'ravi@example.com'
            && $n->details['Mobile'] === '9876543210'
            && $n->details['Signed up from'] === 'Mobile app (Android v0.1.0)'
            && str_contains((string) $n->adminUrl, '/admin/');
    });
    Notification::assertNotSentTo($this->group, NewSignupNotification::class);
});

it('emails the super admins when someone signs up on the web', function () {
    Filament::setCurrentPanel('app');

    Livewire::test(Register::class)
        ->fillForm([
            'name' => 'Meera', 'business_name' => 'Meera Stores', 'email' => 'meera@example.com', 'mobile' => '9123456780',
            'password' => 'Secret#123', 'passwordConfirmation' => 'Secret#123',
        ])
        ->call('register')
        ->assertHasNoFormErrors();

    Notification::assertSentTo($this->super, NewSignupNotification::class,
        fn (NewSignupNotification $n): bool => $n->details['Signed up from'] === 'Web' && $n->details['Business name'] === 'Meera Stores');
});

it('requires a valid mobile number to sign up', function () {
    $payload = ['name' => 'A', 'business_name' => 'B', 'email' => 'a@example.com', 'password' => 'Secret#123', 'password_confirmation' => 'Secret#123', 'device_name' => 'x'];
    $this->postJson('/api/v1/auth/register', $payload)->assertStatus(422)->assertJsonValidationErrors('mobile', 'errors');
    $this->postJson('/api/v1/auth/register', $payload + ['mobile' => '12345'])->assertStatus(422)->assertJsonValidationErrors('mobile', 'errors');
    Notification::assertNothingSent();

    $other = $this->makeUser();
    $other->forceFill(['mobile' => '9988776655'])->save();
    $this->postJson('/api/v1/auth/register', $payload + ['mobile' => '9988776655'])->assertStatus(422)
        ->assertJsonPath('errors.mobile.0', 'This mobile number is already registered.');

    // Profile: someone else's number is refused, your own is fine.
    $me = $this->makeUser();
    $me->forceFill(['mobile' => '9123123123'])->save();
    Sanctum::actingAs($me);
    $this->putJson('/api/v1/auth/me', ['mobile' => '9988776655'])->assertStatus(422);
    $this->putJson('/api/v1/auth/me', ['mobile' => '9123123123', 'name' => 'Me'])->assertOk();
});

it('changes the password from the app, keeps this device and signs out the others', function () {
    $user = $this->makeUser();
    $user->createToken('old phone');
    $token = $user->createToken('this phone')->plainTextToken;

    $this->withToken($token)->putJson('/api/v1/auth/password', [
        'current_password' => 'wrong-one', 'password' => 'NewPass#123', 'password_confirmation' => 'NewPass#123',
    ])->assertStatus(422);

    $this->withToken($token)->putJson('/api/v1/auth/password', [
        'current_password' => 'password123', 'password' => 'NewPass#123', 'password_confirmation' => 'NewPass#123',
    ])->assertOk();

    expect(Hash::check('NewPass#123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->pluck('name')->all())->toBe(['this phone'])
        ->and(Activity::query()->where('description', 'password changed (app)')->exists())->toBeTrue();
    Notification::assertSentTo($user, PasswordChangedNotification::class);
});

it('sends a reset link and resets the password from the app, signing out every device', function () {
    $user = $this->makeUser();
    $user->createToken('phone');

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk();
    Notification::assertSentTo($user, ResetPassword::class);

    $token = Password::createToken($user);
    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'email' => $user->email, 'password' => 'Reset#1234', 'password_confirmation' => 'Reset#1234',
    ])->assertOk();

    expect(Hash::check('Reset#1234', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
    Notification::assertSentTo($user, PasswordChangedNotification::class);
});

it('changes the password from the web profile page', function () {
    $user = $this->makeUser();
    $company = $this->makeCompany($user);
    $user->createToken('phone');
    $this->actingAs($user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($company);

    Livewire::test(EditProfile::class)
        ->callAction('changePassword', ['current_password' => 'password123', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertHasActionErrors(['password']);

    Livewire::test(EditProfile::class)
        ->callAction('changePassword', ['current_password' => 'password123', 'password' => 'NewPass#123', 'password_confirmation' => 'NewPass#123'])
        ->assertHasNoActionErrors();

    expect(Hash::check('NewPass#123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
    Notification::assertSentTo($user, PasswordChangedNotification::class);
});
