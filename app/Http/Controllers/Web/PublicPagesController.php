<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Actions\Account\ProfileActions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * Public pages (T-045, T-042, T-134): landing, privacy policy, terms and the
 * account deletion page that the app stores link to.
 */
final class PublicPagesController extends Controller
{
    public function home(): View
    {
        return view('public.home');
    }

    public function privacy(): View
    {
        return view('public.privacy');
    }

    public function terms(): View
    {
        return view('public.terms');
    }

    public function deleteAccountForm(): View
    {
        return view('public.delete-account');
    }

    public function deleteAccount(Request $request): View
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'confirm' => ['accepted'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();
        if ($user === null || ! Hash::check($data['password'], $user->password) || $user->account === null) {
            return view('public.delete-account', ['failed' => true, 'email' => $data['email']]);
        }
        if (! $user->hasOwnAccount()) {
            return view('public.delete-account', ['refused' => ProfileActions::OWNER_ONLY, 'email' => $data['email']]);
        }

        if ($user->account->deletion_requested_at === null) {
            $user->account->forceFill(['deletion_requested_at' => now()])->save();
            activity()->performedOn($user->account)->causedBy($user)->log('account deletion requested (web page)');
        }
        $user->tokens()->delete();

        return view('account.message', [
            'title' => 'Deletion requested',
            'message' => 'Your account and all its companies will be permanently deleted after 30 days. To cancel, email '.config('billing.support_email').' before then.',
        ]);
    }
}
