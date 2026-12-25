<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Saas\AdminStats;
use App\Domain\Saas\Features;
use App\Domain\Saas\SubscriberAdmin;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Account;
use App\Models\AccountMember;
use App\Models\Company;
use App\Models\Plan;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** Admin API for the app (module 02 + 22, T-049). Same Actions as the admin web panel. */
final class AdminController extends Controller
{
    public function __construct(private readonly SubscriberAdmin $service) {}

    public function stats(Request $request): JsonResponse
    {
        return ApiResponse::data(['tiles' => app(AdminStats::class)->tiles($this->admin($request))]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([Account::STATUS_ACTIVE, Account::STATUS_SUSPENDED])],
            'deletion_requested' => ['nullable', 'boolean'],
        ]);

        $q = Account::query()->managedBy($this->admin($request))->with(['plan', 'admin'])->withCount(['companies', 'users'])
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('mobile', 'like', $term));
            })
            ->when($request->filled('status'), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->has('deletion_requested'), fn (Builder $q) => $request->boolean('deletion_requested') ? $q->whereNotNull('deletion_requested_at') : $q->whereNull('deletion_requested_at'))
            ->when($request->filled('admin_id') && $this->admin($request)->isSuperAdmin(), fn (Builder $q) => $q->where('admin_id', $request->integer('admin_id')))
            ->latest();
        $ids = (clone $q)->reorder()->pluck('id');
        $page = $q->paginate(ApiResponse::perPage());

        return response()->json([
            'data' => collect($page->items())->map(fn (Account $a) => self::account($a))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
                'totals' => [
                    'count' => $ids->count(),
                    'companies' => Company::query()->withoutGlobalScopes()->whereIn('account_id', $ids)->count(),
                    'users' => User::query()->whereNull('removed_at')->whereIn('account_id', $ids)->count() + AccountMember::query()->whereIn('account_id', $ids)->count(),
                ]],
        ]);
    }

    public function showAccount(Request $request, int $id): JsonResponse
    {
        return ApiResponse::data(self::accountDetail($this->findAccount($id, $request)));
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:150', 'unique:users,email'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/', 'unique:users,mobile'],
            'password' => ['nullable', 'string', PasswordRule::min(8)],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'admin_id' => ['nullable', 'integer'],
        ], AuthController::MOBILE_MESSAGES);
        $account = $this->service->create($this->admin($request), $data);

        return ApiResponse::data(self::accountDetail($this->findAccount($account->id, $request)), status: 201,
            message: empty($data['password']) ? 'Subscriber added. A set-password email was sent to the owner.' : 'Subscriber added.');
    }

    public function suspend(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $account = $this->findAccount($id, $request);
        $this->service->suspend($this->admin($request), $account, $data['reason'] ?? null);

        return ApiResponse::data(self::accountDetail($this->findAccount($id, $request)), message: 'Subscriber suspended.');
    }

    public function reactivate(Request $request, int $id): JsonResponse
    {
        $this->service->reactivate($this->admin($request), $this->findAccount($id, $request));

        return ApiResponse::data(self::accountDetail($this->findAccount($id, $request)), message: 'Subscriber reactivated.');
    }

    public function impersonate(Request $request, int $id): JsonResponse
    {
        $result = $this->service->issueImpersonationToken($this->admin($request), $this->findAccount($id, $request));

        return ApiResponse::data([
            'token' => $result['token'],
            'expires_at' => now()->addHours(2)->toIso8601String(),
            'user' => AuthController::user($result['user'], $this->admin($request)),
        ]);
    }

    public function plans(): JsonResponse
    {
        return ApiResponse::data(Plan::query()->withCount('accounts')->orderBy('sort')->orderBy('id')->get()->map(fn (Plan $p) => self::plan($p))->all());
    }

    public function storePlan(Request $request): JsonResponse
    {
        $data = $request->validate(self::planRules(null));
        $plan = Plan::query()->create($data);
        activity('admin')->performedOn($plan)->causedBy($this->admin($request))->log('plan created');

        return ApiResponse::data(self::plan($plan->loadCount('accounts')), status: 201);
    }

    public function updatePlan(Request $request, int $id): JsonResponse
    {
        $plan = Plan::query()->findOrFail($id);
        $data = $request->validate(self::planRules($plan));
        unset($data['code']);
        $plan->update($data);
        app(SubscriberAdmin::class)->planEdited($plan);
        activity('admin')->performedOn($plan)->causedBy($this->admin($request))->log('plan updated');

        return ApiResponse::data(self::plan($plan->loadCount('accounts')));
    }

    /** @return array<string, list<mixed>> */
    private static function planRules(?Plan $plan): array
    {
        $req = $plan === null ? 'required' : 'sometimes';

        return [
            'code' => [$plan === null ? 'required' : 'prohibited', 'string', 'max:30', 'alpha_dash', 'unique:plans,code'],
            'name' => [$req, 'string', 'max:60'],
            'audience' => [$plan === null ? 'sometimes' : 'prohibited', Rule::in([Plan::SUBSCRIBER, Plan::GROUP_ADMIN])],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'interval' => ['sometimes', 'nullable', Rule::in(['month', 'year', 'none'])],
            'limits' => ['sometimes', 'nullable', 'array:max_companies,max_users,max_subscribers,features'],
            'limits.max_companies' => ['nullable', 'integer', 'min:1'],
            'limits.max_users' => ['nullable', 'integer', 'min:1'],
            'limits.max_subscribers' => ['nullable', 'integer', 'min:1'],
            'limits.features' => ['required_with:limits', 'array'],
            'limits.features.*' => [Rule::in(['*', ...array_keys(Features::ALL)])],
            'is_active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /** Super: assign a subscriber to a group admin (or none). */
    public function assignAdmin(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['admin_id' => ['present', 'nullable', 'integer']]);
        $this->service->assignAdmin($this->admin($request), $this->findAccount($id, $request), $data['admin_id'] !== null ? (int) $data['admin_id'] : null);

        return ApiResponse::data(self::accountDetail($this->findAccount($id, $request)));
    }

    public function admins(Request $request): JsonResponse
    {
        $q = User::query()->where('admin_role', User::ROLE_GROUP)->withCount('managedAccounts')
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('mobile', 'like', $term));
            })
            ->orderBy('name');
        $total = (clone $q)->count();
        $page = $q->paginate(ApiResponse::perPage());

        return response()->json([
            'data' => collect($page->items())->map(fn (User $u) => self::groupAdmin($u))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
                'totals' => ['count' => $total, 'accounts' => Account::query()->whereNotNull('admin_id')->count()]],
        ]);
    }

    public function storeAdmin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150', 'unique:users,email'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/', 'unique:users,mobile'],
            'password' => ['nullable', 'string', PasswordRule::min(8)],
        ]);
        $user = $this->service->createGroupAdmin($this->admin($request), $data);

        return ApiResponse::data(self::groupAdmin($user->loadCount('managedAccounts')), status: 201,
            message: empty($data['password']) ? 'Group admin added. A set-password email was sent.' : 'Group admin added.');
    }

    public function updateAdmin(Request $request, int $id): JsonResponse
    {
        $groupAdmin = User::query()->where('admin_role', User::ROLE_GROUP)->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'mobile' => ['sometimes', 'nullable', 'regex:/^[6-9]\d{9}$/', Rule::unique('users', 'mobile')->ignore($groupAdmin->id)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $user = $this->service->updateGroupAdmin($this->admin($request), $groupAdmin, $data);

        return ApiResponse::data(self::groupAdmin($user->loadCount('managedAccounts')));
    }

    /** Scoped lookup: a subscriber outside a group admin's list is a 404. */
    private function findAccount(int $id, Request $request): Account
    {
        return Account::query()->managedBy($this->admin($request))->with(['plan', 'admin'])->withCount(['companies', 'users'])->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private static function groupAdmin(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'mobile' => $u->mobile,
            'is_active' => $u->is_active !== false,
            'accounts_count' => (int) $u->getAttribute('managed_accounts_count'),
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }

    private function admin(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /** @return array<string, mixed> */
    private static function account(Account $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'email' => $a->email,
            'mobile' => $a->mobile,
            'plan' => $a->plan ? ['id' => $a->plan->id, 'name' => $a->plan->name] : null,
            'admin' => ($g = $a->getRelationValue('admin')) instanceof User ? ['id' => $g->id, 'name' => $g->name] : null,
            'status' => $a->status,
            'companies_count' => (int) $a->getAttribute('companies_count'),
            'users_count' => (int) $a->getAttribute('users_count'),
            'created_at' => $a->created_at?->toIso8601String(),
            'deletion_requested_at' => $a->deletion_requested_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function accountDetail(Account $a): array
    {
        $companies = Company::query()->withoutGlobalScopes()->with('state')->where('account_id', $a->id)->orderBy('id')->get();

        return [
            ...self::account($a),
            'users' => $a->users()->orderBy('id')->get()->concat($a->members()->with('user')->orderBy('id')->get()->map(fn (AccountMember $m) => $m->user)->filter())->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'email_verified_at' => $u->email_verified_at?->toIso8601String(),
                'last_login_at' => $u->last_login_at?->toIso8601String(),
            ])->all(),
            'companies' => $companies->map(fn (Company $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'gstin' => $c->gstin,
                'state_name' => $c->state?->name,
                'created_at' => $c->created_at?->toIso8601String(),
            ])->all(),
            'vouchers_count' => Voucher::query()->withoutGlobalScopes()->whereIn('company_id', $companies->pluck('id'))->count(),
        ];
    }

    /** @return array<string, mixed> */
    private static function plan(Plan $p): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'audience' => $p->audience,
            'price' => $p->price !== null ? (string) $p->price : '0.00',
            'interval' => $p->interval,
            'limits' => $p->limits ?? (object) [],
            'is_active' => $p->is_active,
            'is_default' => $p->code === 'free',
            'sort' => $p->sort,
            'accounts_count' => (int) $p->getAttribute('accounts_count'),
        ];
    }
}
