<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/** Links sent by email (module 01): verify email, reset password. Work for web and app users. */
final class AccountLinksController extends Controller
{
    public function verify(Request $request, int $id, string $hash): View
    {
        $user = User::query()->findOrFail($id);
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return view('account.message', ['title' => 'Email verified', 'message' => 'Your email is verified. You can now log in on the web or in the Aristo app.']);
    }

    public function showReset(Request $request, string $token): View
    {
        return view('account.reset', ['token' => $token, 'email' => (string) $request->query('email', '')]);
    }

    public function reset(Request $request): View
    {
        $data = $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            return view('account.reset', ['token' => $data['token'], 'email' => $data['email'], 'error' => __($status === Password::INVALID_USER ? Password::INVALID_TOKEN : $status)]);
        }

        return view('account.message', ['title' => 'Password changed', 'message' => 'Your password has been changed. Please log in again on all devices.']);
    }
}
