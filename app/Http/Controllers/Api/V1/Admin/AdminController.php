<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Saas\SubscriberAdmin;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Account;
use App\Models\Company;
use App\Models\Plan;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** Admin API for the app (module 02 + 22, T-049). Same Actions as the admin web panel. */
final class AdminController extends Controller
{
    public function __construct(private readonly SubscriberAdmin $service) {}

    public function stats(): JsonResponse
    {
        $tiles = [
            ['key' => 'subscribers', 'label' => 'Subscribers', 'value' => Account::query()->count()],
            ['key' => 'new_7_days', 'label' => 'New in 7 days', 'value' => Account::query()->where('created_at', '>=', now()->subDays(7))->count()],
            ['key' => 'suspended', 'label' => 'Suspended', 'value' => Account::query()->where('status', Account::STATUS_SUSPENDED)->count()],
            ['key' => 'deletion_requested', 'label' => 'Deletion requested', 'value' => Account::query()->whereNotNull('deletion_requested_at')->count()],
            ['key' => 'users', 'label' => 'Users', 'value' => User::query()->whereNotNull('account_id')->count()],
            ['key' => 'companies', 'label' => 'Companies', 'value' => Company::query()->withoutGlobalScopes()->count()],
            ['key' => 'vouchers_today', 'label' => 'Vouchers today', 'value' => Voucher::query()->withoutGlobalScopes()->whereDate('created_at', today())->count()],
            ['key' => 'vouchers_total', 'label' => 'Vouchers total', 'value' => Voucher::query()->withoutGlobalScopes()->count()],
            ['key' => 'failed_jobs', 'label' => 'Failed jobs', 'value' => DB::table('failed_jobs')->count()],
        ];

        return ApiResponse::data(['tiles' => array_map(fn (array $t) => [...$t, 'value' => (string) $t['value']], $tiles)]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([Account::STATUS_ACTIVE, Account::STATUS_SUSPENDED])],
            'deletion_requested' => ['nullable', 'boolean'],
        ]);

        $page = Account::query()->with('plan')->withCount(['companies', 'users'])
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('mobile', 'like', $term));
            })
            ->when($request->filled('status'), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->has('deletion_requested'), fn (Builder $q) => $request->boolean('deletion_requested') ? $q->whereNotNull('deletion_requested_at') : $q->whereNull('deletion_requested_at'))
            ->latest()
            ->paginate(ApiResponse::perPage());

        return response()->json([
            'data' => collect($page->items())->map(fn (Account $a) => self::account($a))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function showAccount(int $id): JsonResponse
    {
        return ApiResponse::data(self::accountDetail($this->findAccount($id)));
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:150', 'unique:users,email'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'password' => ['nullable', 'string', PasswordRule::min(8)],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
        ]);
        $account = $this->service->create($this->admin($request), $data);

        return ApiResponse::data(self::accountDetail($this->findAccount($account->id)), status: 201,
            message: empty($data['password']) ? 'Subscriber added. A set-password email was sent to the owner.' : 'Subscriber added.');
    }

    public function suspend(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $account = $this->findAccount($id);
        $this->service->suspend($this->admin($request), $account, $data['reason'] ?? null);

        return ApiResponse::data(self::accountDetail($this->findAccount($id)), message: 'Subscriber suspended.');
    }

    public function reactivate(Request $request, int $id): JsonResponse
    {
        $this->service->reactivate($this->admin($request), $this->findAccount($id));

        return ApiResponse::data(self::accountDetail($this->findAccount($id)), message: 'Subscriber reactivated.');
    }

    public function impersonate(Request $request, int $id): JsonResponse
    {
        $result = $this->service->issueImpersonationToken($this->admin($request), $this->findAccount($id));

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
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'interval' => ['sometimes', 'nullable', Rule::in(['month', 'year', 'none'])],
            'limits' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    private function findAccount(int $id): Account
    {
        return Account::query()->with('plan')->withCount(['companies', 'users'])->findOrFail($id);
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
            'users' => $a->users()->orderBy('id')->get()->map(fn (User $u) => [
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
