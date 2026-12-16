<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Creates (or promotes) a SaaS admin for /billing/admin. Prints a one-time password for a new user. */
final class MakePlatformAdmin extends Command
{
    protected $signature = 'billing:make-admin {email} {--name=Admin}';

    protected $description = 'Create or promote a platform admin user';

    public function handle(): int
    {
        $email = strtolower((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();
        if ($user !== null) {
            $user->forceFill(['is_platform_admin' => true])->save();
            $this->info("{$email} is now a platform admin.");

            return self::SUCCESS;
        }
        $password = Str::password(16, symbols: false);
        User::query()->forceCreate([
            'name' => (string) $this->option('name'), 'email' => $email, 'password' => $password,
            'is_platform_admin' => true, 'email_verified_at' => now(),
        ]);
        $this->info("Created admin {$email}. One-time password: {$password}");
        $this->line('Change it after the first login (profile menu).');

        return self::SUCCESS;
    }
}
