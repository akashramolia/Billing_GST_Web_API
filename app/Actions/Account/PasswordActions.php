<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Str;

/** Change / reset password (module 01), shared by the API, the web panels and the emailed reset link. */
final class PasswordActions
{
    /**
     * Change the password of a signed-in user. Every other device is signed out:
     * all API tokens except $keepTokenId are revoked (the web keeps its own session).
     */
    public function change(User $user, string $password, string $via, ?int $keepTokenId = null): void
    {
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        $user->tokens()->when($keepTokenId !== null, fn ($q) => $q->whereKeyNot($keepTokenId))->delete();
        $this->changed($user, "password changed ({$via})");
    }

    /**
     * Listener for Laravel's PasswordReset event, fired by every reset path (API, emailed link page,
     * the web panel's own reset page): sign out every device, log it and tell the owner.
     */
    public function onReset(PasswordReset $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }
        $user->tokens()->delete();
        $this->changed($user, 'password reset by email link');
    }

    /** Audit log + "your password was changed" email (SECURITY: tell the owner about every change). */
    public function changed(User $user, string $log): void
    {
        activity()->performedOn($user)->causedBy($user)->log($log);
        $user->notify(new PasswordChangedNotification(now()));
    }
}
