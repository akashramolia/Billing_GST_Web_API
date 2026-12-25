<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Account\TeamActions;
use App\Domain\Access\Permissions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Account;
use App\Models\AccountMember;
use App\Models\AccountRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The owner's users and roles (module 30). Routes are owner-only. */
final class TeamController extends Controller
{
    public function __construct(private readonly TeamActions $actions) {}

    public function users(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $rows = $account->members()->with(['user', 'role', 'companies'])->orderBy('name')->get();

        return ApiResponse::data([self::ownerRow($this->owner($request)), ...$rows->map(fn (AccountMember $m): array => self::member($m))->all()], ['totals' => [
            'count' => $rows->count() + 1, 'active' => $rows->where('is_active', true)->count() + 1,
        ]]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150'],
            'mobile' => ['required', 'regex:/^[6-9]\d{9}$/'],
            'account_role_id' => ['required', 'integer'],
            'company_ids' => ['sometimes', 'array'],
            'company_ids.*' => ['integer'],
        ], AuthController::MOBILE_MESSAGES);

        return ApiResponse::data(self::member($this->actions->addUser($this->owner($request), $data)), status: 201, message: 'User added. We sent them an email.');
    }

    public function updateUser(Request $request, int $id): JsonResponse
    {
        $member = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'mobile' => ['sometimes', 'required', 'regex:/^[6-9]\d{9}$/'],
            'account_role_id' => ['sometimes', 'required', 'integer'],
            'company_ids' => ['sometimes', 'array'],
            'company_ids.*' => ['integer'],
            'is_active' => ['sometimes', 'boolean'],
        ], AuthController::MOBILE_MESSAGES);

        return ApiResponse::data(self::member($this->actions->updateUser($this->owner($request), $member, $data)));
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

    /** @return array<string, mixed> the id is that of the login */
    private static function member(AccountMember $m): array
    {
        $m->loadMissing(['user', 'role', 'companies']);

        return [
            'id' => $m->user_id, 'name' => $m->name, 'email' => $m->user?->email, 'mobile' => $m->mobile,
            'is_owner' => false, 'is_active' => $m->is_active,
            'role' => $m->role !== null ? ['id' => $m->role->id, 'name' => $m->role->name] : null,
            // Companies assigned to them. Empty for the owner, who has all.
            'companies' => $m->companies->map(fn (Company $c): array => ['id' => $c->id, 'name' => $c->name])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function ownerRow(User $u): array
    {
        return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'mobile' => $u->mobile, 'is_owner' => true, 'is_active' => true, 'role' => null, 'companies' => []];
    }

    /** @return array<string, mixed> */
    private static function role(AccountRole $r): array
    {
        return ['id' => $r->id, 'name' => $r->name, 'permissions' => (object) Permissions::clean($r->permissions), 'users_count' => (int) ($r->getAttribute('users_count') ?? $r->users()->count())];
    }

    private function find(Request $request, int $id): AccountMember
    {
        return $this->account($request)->members()->where('user_id', $id)->firstOrFail();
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
