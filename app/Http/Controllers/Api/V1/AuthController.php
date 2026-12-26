<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Account\PasswordActions;
use App\Actions\Account\ProfileActions;
use App\Domain\Access\Permissions;
use App\Domain\Saas\AccountProvisioner;
use App\Domain\Saas\PlanGate;
use App\Domain\Saas\SubscriberAdmin;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\User;
use App\Support\Ui\Themes;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** Module 01 — API auth with Sanctum personal access tokens. */
final class AuthController extends Controller
{
    /** Mobile is required at sign-up and unique across all users (Akash, 18 Dec). */
    public const MOBILE_MESSAGES = [
        'mobile.regex' => 'Enter a 10 digit Indian mobile number.',
        'mobile.unique' => 'This mobile number is already registered.',
    ];

    public function register(Request $request, AccountProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:150', 'unique:users,email'],
            'mobile' => ['required', 'regex:/^[6-9]\d{9}$/', 'unique:users,mobile'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
            'device_name' => ['required', 'string', 'max:100', 'not_regex:/^\s*impersonation:/i'],
        ], self::MOBILE_MESSAGES);

        $user = $provisioner->register($data);
        event(new Registered($user));

        return ApiResponse::data([
            'token' => $user->createToken($data['device_name'])->plainTextToken,
            'user' => self::user($user),
        ], status: 201, message: 'Account created. Please verify your email.');
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100', 'not_regex:/^\s*impersonation:/i'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();
        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['These credentials do not match our records.']]);
        }
        $blocked = $user->account === null
            ? $user->is_platform_admin && ! $user->isAdmin()
            : ! $user->account->isOpen();
        if ($blocked) {
            return response()->json(['message' => 'Account suspended or scheduled for deletion. Contact support.', 'code' => 'ACCOUNT_SUSPENDED'], 403);
        }
        if (! $user->isActiveLogin()) {
            return response()->json(['message' => User::TURNED_OFF, 'code' => 'USER_INACTIVE'], 403);
        }
        $user->forceFill(['last_login_at' => now()])->save();

        return ApiResponse::data([
            'token' => $user->createToken($data['device_name'])->plainTextToken,
            'user' => self::user($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::data(null, message: 'Logged out.');
    }

    /** Ends an app impersonation session: revokes the impersonation token (T-049). */
    public function endImpersonation(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        $admin = SubscriberAdmin::impersonatorOf($request->user());
        if ($admin === null || ! $token instanceof PersonalAccessToken) {
            return response()->json(['message' => 'This session is not an impersonation.', 'code' => 'NOT_IMPERSONATING'], 422);
        }
        if ($request->user()->account !== null) {
            app(SubscriberAdmin::class)->logImpersonation($admin, $request->user()->account, 'impersonation ended', 'api');
        }
        $token->delete();

        return ApiResponse::data(null, message: 'Impersonation ended.');
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::sendResetLink($request->only('email'));

        // Same answer whether or not the email exists (no account enumeration).
        return ApiResponse::data(null, message: 'If the email is registered, a reset link has been sent.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset($request->only('email', 'password', 'password_confirmation', 'token'), function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status === Password::INVALID_USER ? Password::INVALID_TOKEN : $status)]]);
        }

        return ApiResponse::data(null, message: 'Password has been reset. Please log in.');
    }

    public function resendVerification(Request $request): JsonResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return ApiResponse::data(null, message: 'Email already verified.');
        }
        $request->user()->sendEmailVerificationNotification();

        return ApiResponse::data(null, message: 'Verification email sent.');
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::data(self::user($request->user()));
    }

    public function updateMe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'mobile' => ['sometimes', 'nullable', 'regex:/^[6-9]\d{9}$/', Rule::unique('users', 'mobile')->ignore($request->user()->id)],
            'theme' => ['sometimes', Rule::in(Themes::keys())],
            'business_name' => ['sometimes', 'required', 'string', 'max:150'],
        ], self::MOBILE_MESSAGES);
        abort_if(isset($data['business_name']) && $data['business_name'] !== $request->user()->account?->name && ! $request->user()->allows(Permissions::OWNER), 403, 'Only the owner can change the business name.');
        app(ProfileActions::class)->update($request->user(), $data);

        return ApiResponse::data(self::user($request->user()));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);
        $user = $request->user();
        $current = $user->currentAccessToken();
        app(PasswordActions::class)->change($user, $request->string('password')->toString(), 'app', $current instanceof PersonalAccessToken ? (int) $current->getKey() : null);

        return ApiResponse::data(null, message: 'Password changed. Other devices were logged out.');
    }

    public function devices(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();

        return ApiResponse::data($request->user()->tokens()->latest('last_used_at')->get()->map(fn ($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'is_current' => $current !== null && $t->id === $current->id,
        ])->all());
    }

    public function revokeDevice(Request $request, int $id): JsonResponse
    {
        $request->user()->tokens()->whereKey($id)->firstOrFail()->delete();

        return response()->json(null, 204);
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password:sanctum']]);
        abort_unless($request->user()->allows(Permissions::OWNER), 403, ProfileActions::OWNER_ONLY);
        app(ProfileActions::class)->requestDeletion($request->user(), 'app');

        return ApiResponse::data(null, message: 'Your account is scheduled for deletion in 30 days. Contact support to cancel.');
    }

    /**
     * What the user may do in the subscriber this request is about: the owner everything, others what their role allows (module 30).
     *
     * @return array{is_owner: bool, role: array{id: int, name: string}|null, permissions: object}
     */
    public static function access(User $user): array
    {
        $role = $user->contextRole();

        return [
            'is_owner' => $user->isOwner(),
            'role' => $role !== null ? ['id' => $role->id, 'name' => $role->name] : null,
            'permissions' => (object) $user->permissions(),
        ];
    }

    /** @return array<string, mixed> */
    public static function user(User $user, ?User $impersonator = null): array
    {
        $impersonator ??= SubscriberAdmin::impersonatorOf($user);

        $account = $user->contextAccount();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'business_name' => $user->account?->name,
            'email_verified' => $user->email_verified_at !== null,
            'theme' => Themes::keyFor($user),
            'is_platform_admin' => (bool) $user->is_platform_admin,
            'admin_role' => $user->adminRole(),
            'impersonator' => $impersonator ? ['id' => $impersonator->id, 'name' => $impersonator->name] : null,
            // For app builds from before T-279. A person can have a role in several subscribers: see `access` of GET /companies.
            ...self::access($user),
            // Bank Book → Import bank statement (T-231): admins and group admins, also while impersonating.
            'can_import_bank_statements' => $impersonator !== null || $user->isAdmin(),
            // Screens the app leaves out. Never send the plan itself: the app must not mention plans (module 32).
            'unavailable' => $account !== null ? app(PlanGate::class)->hiddenInApp($account)
                : ($user->isGroupAdmin() && ! app(PlanGate::class)->allowsSubscriber($user) ? ['add_subscriber'] : []),
            'account' => $user->account ? [
                'id' => $user->account->id,
                'name' => $user->account->name,
                'status' => $user->account->status,
            ] : null,
        ];
    }
}
