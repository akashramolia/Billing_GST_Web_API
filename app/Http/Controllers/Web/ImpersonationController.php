<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\SubscriberAdmin;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Web impersonation (module 02, T-047/T-048). The admin's id is kept in the session
 * while the session is logged in as the subscriber's owner.
 */
final class ImpersonationController extends Controller
{
    public const SESSION_KEY = 'impersonator_id';

    /** Start (called from the admin panel action). */
    public static function start(User $admin, Account $account, SubscriberAdmin $service): void
    {
        $owner = $service->impersonationTarget($account, $admin);
        $service->logImpersonation($admin, $account, 'impersonation started', 'web');
        Auth::guard('web')->login($owner);
        session()->put(self::SESSION_KEY, $admin->id);
    }

    public function stop(Request $request, SubscriberAdmin $service): RedirectResponse
    {
        $admin = $this->impersonator($request);
        if ($admin === null) {
            return redirect()->to(url('app'));
        }
        $account = $request->user()?->account;
        if ($account !== null) {
            $service->logImpersonation($admin, $account, 'impersonation ended', 'web');
        }
        Auth::guard('web')->login($admin);
        $request->session()->forget(self::SESSION_KEY);

        return redirect()->to(url('admin/subscribers'));
    }

    public function switch(Request $request, SubscriberAdmin $service): RedirectResponse
    {
        $admin = $this->impersonator($request);
        abort_if($admin === null, 403);
        $data = $request->validate(['account_id' => ['required', 'integer', 'exists:accounts,id']]);
        $account = Account::query()->findOrFail((int) $data['account_id']);

        try {
            $owner = $service->impersonationTarget($account, $admin);
        } catch (DomainException $e) {
            return back()->with('impersonation_error', $e->getMessage());
        }

        $current = $request->user()?->account;
        if ($current !== null) {
            $service->logImpersonation($admin, $current, 'impersonation ended', 'web');
        }
        $service->logImpersonation($admin, $account, 'impersonation started', 'web');
        Auth::guard('web')->login($owner);
        $request->session()->put(self::SESSION_KEY, $admin->id);

        return redirect()->to(url('app'));
    }

    private function impersonator(Request $request): ?User
    {
        $id = $request->session()->get(self::SESSION_KEY);
        if ($id === null) {
            return null;
        }
        $admin = User::query()->find((int) $id);

        return $admin !== null && $admin->isAdmin() ? $admin : null;
    }
}
