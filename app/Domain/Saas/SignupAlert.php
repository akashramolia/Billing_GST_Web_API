<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Filament\Admin\Resources\Accounts\AccountResource;
use App\Models\Account;
use App\Models\User;
use App\Notifications\NewSignupNotification;
use Filament\Auth\Events\Registered as FilamentRegistered;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tells the platform (super) admins about every self sign-up, from the web or the app (module 02).
 * Listens to Laravel's Registered event (API) and Filament's Registered event (web sign-up page).
 * The email is queued, so sign-up never waits for (or fails on) the mail server.
 */
final class SignupAlert
{
    /** Laravel's event (API) or Filament's own event (web sign-up page). */
    public function handle(Registered|FilamentRegistered $event): void
    {
        $user = $event instanceof FilamentRegistered ? $event->getUser() : $event->user;
        if (! $user instanceof User || $user->account_id === null) {
            return;
        }
        $admins = User::query()->where('is_platform_admin', true)->get()->filter(fn (User $u): bool => $u->isSuperAdmin());
        if ($admins->isEmpty()) {
            return;
        }

        $account = $user->account;
        $details = array_filter([
            'Name' => $user->name,
            'Business name' => $account?->name,
            'Email' => $user->email,
            'Mobile' => $user->mobile ?? '-',
            'Signed up from' => $this->source(),
            'Plan' => $account?->plan->name ?? 'Free',
            'Time' => now()->timezone('Asia/Kolkata')->format('d M Y, h:i A').' (IST)',
            'Subscriber ID' => (string) $user->account_id,
            'Total subscribers now' => (string) Account::query()->count(),
        ], fn ($v) => $v !== null && $v !== '');

        Notification::send($admins, new NewSignupNotification((string) ($account->name ?? $user->name), $details, $this->adminUrl((int) $user->account_id)));
    }

    private function source(): string
    {
        $request = request();
        if (! $request->is('api/*')) {
            return 'Web';
        }
        $platform = ucfirst(strtolower((string) $request->header('X-App-Platform', '')));
        $version = (string) $request->header('X-App-Version', '');

        return trim('Mobile app '.($platform !== '' ? "({$platform}".($version !== '' ? " v{$version}" : '').')' : ''));
    }

    private function adminUrl(int $accountId): ?string
    {
        try {
            return AccountResource::getUrl('view', ['record' => $accountId], panel: 'admin');
        } catch (Throwable) {
            return null;
        }
    }
}
