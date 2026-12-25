<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Account\TeamActions;
use App\Domain\Access\Permissions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Account;
use App\Models\AccountRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** The owner's users and roles (module 30). Routes are owner-only. */
final class TeamController extends Controller
{
    public function __construct(private readonly TeamActions $actions) {}

    public function users(Request $request): JsonResponse
    {
        $rows = $this->account($request)->users()->with(['role', 'assignedCompanies'])->orderByDesc('is_owner')->orderBy('name')->get();

        return ApiResponse::data($rows->map(fn (User $u): array => self::user($u))->all(), ['totals' => [
            'count' => $rows->count(), 'active' => $rows->filter(fn (User $u): bool => $u->isActiveMember())->count(),
        ]]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150', 'unique:users,email'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/', 'unique:users,mobile'],
            'password' => ['nullable', 'string', PasswordRule::min(8)],
            'account_role_id' => ['required', 'integer'],
            'company_ids' => ['sometimes', 'array'],
            'company_ids.*' => ['integer'],
        ], AuthController::MOBILE_MESSAGES + ['email.unique' => 'This email already has a login. Use another email.']);
        $user = $this->actions->addUser($this->owner($request), $data);

        return ApiResponse::data(self::user($user), status: 201, message: empty($data['password']) ? 'User added. We emailed them a link to set their password.' : 'User added.');
    }

    public function updateUser(Request $request, int $id): JsonResponse
    {
        $user = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'mobile' => ['sometimes', 'nullable', 'regex:/^[6-9]\d{9}$/', Rule::unique('users', 'mobile')->ignore($user->id)],
            'account_role_id' => ['sometimes', 'required', 'integer'],
            'company_ids' => ['sometimes', 'array'],
            'company_ids.*' => ['integer'],
            'is_active' => ['sometimes', 'boolean'],
        ], AuthController::MOBILE_MESSAGES);

        return ApiResponse::data(self::user($this->actions->updateUser($this->owner($request), $user, $data)));
    }

    public function destroyUser(Request $request, int $id): JsonResponse
    {
        $this->actions->removeUser($this->owner($request), $this->find($request, $id));

        return response()->json(null, 204);
    }

    public function passwordLink(Request $request, int $id): JsonResponse
    {
        $this->actions->sendPasswordLink($this->owner($request), $this->find($request, $id));

        return ApiResponse::data(null, message: 'We emailed them a link to set a new password.');
    }

    /** Roles, with everything a role can allow in meta.areas. */
    public function roles(Request $request): JsonResponse
    {
        $rows = $this->account($request)->roles()->withCount('users')->orderBy('name')->get();

        return ApiResponse::data($rows->map(fn (AccountRole $r): array => self::role($r))->all(), ['areas' => Permissions::catalogue(), 'totals' => ['count' => $rows->count()]]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        return ApiResponse::data(self::role($this->actions->saveRole($this->owner($request), $request->validate(self::roleRules(true)))), status: 201);
    }

    public function updateRole(Request $request, int $id): JsonResponse
    {
        $role = $this->account($request)->roles()->findOrFail($id);

        return ApiResponse::data(self::role($this->actions->saveRole($this->owner($request), $request->validate(self::roleRules(false)), $role)));
    }

    public function destroyRole(Request $request, int $id): JsonResponse
    {
        $this->actions->deleteRole($this->owner($request), $this->account($request)->roles()->findOrFail($id));

        return response()->json(null, 204);
    }

    /** @return array<string, list<mixed>> */
    private static function roleRules(bool $new): array
    {
        $need = $new ? 'required' : 'sometimes';

        return ['name' => [$need, 'string', 'max:60'], 'permissions' => [$need, 'array'], 'permissions.*' => ['array'], 'permissions.*.*' => ['string']];
    }

    /** @return array<string, mixed> */
    private static function user(User $u): array
    {
        $u->loadMissing(['role', 'assignedCompanies']);

        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'mobile' => $u->mobile,
            'is_owner' => $u->isOwner(), 'is_active' => $u->isActiveMember(),
            'role' => $u->role !== null ? ['id' => $u->role->id, 'name' => $u->role->name] : null,
            // Companies assigned to them. Empty for the owner, who has all.
            'companies' => $u->assignedCompanies->map(fn (Company $c): array => ['id' => $c->id, 'name' => $c->name])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function role(AccountRole $r): array
    {
        return ['id' => $r->id, 'name' => $r->name, 'permissions' => (object) Permissions::clean($r->permissions), 'users_count' => (int) ($r->getAttribute('users_count') ?? $r->users()->count())];
    }

    private function find(Request $request, int $id): User
    {
        return $this->account($request)->users()->findOrFail($id);
    }

    private function account(Request $request): Account
    {
        return $this->owner($request)->account()->firstOrFail();
    }

    private function owner(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
