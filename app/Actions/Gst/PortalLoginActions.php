<?php

declare(strict_types=1);

namespace App\Actions\Gst;

use App\Models\PortalLogin;
use App\Models\User;

/** Login details of the e-way bill and e-invoice portals (module 28). The password goes in encrypted and never comes out. */
final class PortalLoginActions
{
    public function save(string $service, string $username, string $password, ?User $user): PortalLogin
    {
        return PortalLogin::query()->updateOrCreate(['service' => $service], ['username' => trim($username), 'password' => $password, 'updated_by' => $user?->id]);
    }

    public function remove(string $service): void
    {
        PortalLogin::query()->where('service', $service)->delete();
    }

    /** @return array{service: string, saved: bool, username: ?string, updated_at: ?string} */
    public static function present(string $service, ?PortalLogin $login): array
    {
        return ['service' => $service, 'saved' => $login !== null, 'username' => $login?->username, 'updated_at' => $login?->updated_at?->toIso8601String()];
    }
}
