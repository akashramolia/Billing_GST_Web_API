<?php

declare(strict_types=1);

namespace App\Domain\Gst\Lookup;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstinValidator;
use App\Domain\Saas\PlanGate;
use App\Models\PlatformSetting;
use App\Models\State;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Fetches a business's name and address from its GST number (T-222). The web forms and the API
 * both use this. The service and its API key are chosen by the super admin (admin → GST lookup).
 */
final class GstinLookup
{
    public const PROVIDER = 'gstin_lookup.provider';

    public const API_KEY = 'gstin_lookup.api_key';

    /** '0' when the super admin turned the lookup off for everyone; the key stays saved. */
    public const ENABLED = 'gstin_lookup.enabled';

    private const PER_MINUTE = 10;

    private const PER_DAY = 30;

    private const CACHE_DAYS = 7;

    public function provider(): GstinProvider
    {
        return GstinProvider::tryFrom((string) PlatformSetting::read(self::PROVIDER)) ?? GstinProvider::Jamku;
    }

    public function hasKey(): bool
    {
        return PlatformSetting::read(self::API_KEY) !== null;
    }

    /** The super admin's switch for everyone. On unless it was turned off. */
    public function isOn(): bool
    {
        return PlatformSetting::read(self::ENABLED) !== '0';
    }

    /** Whether this user gets the Fetch button: a key is saved, neither switch is off and it is in the plan. */
    public function isAvailable(?User $user): bool
    {
        $account = $user?->contextAccount();

        return $this->hasKey() && $this->isOn() && $account?->gst_lookup !== false
            && ($account === null || app(PlanGate::class)->allows($account, 'gst_lookup'));
    }

    /** @return array<string, mixed> see GstinDetails::toArray() */
    public function fetch(?string $gstin, User $user): array
    {
        $gstin = GstinValidator::normalize($gstin);
        if ($gstin === null) {
            throw self::fail('Enter the GSTIN first.', 'VALIDATION_FAILED');
        }
        $errors = GstinValidator::errors($gstin);
        if ($errors !== []) {
            throw self::fail($errors[0], 'VALIDATION_FAILED');
        }
        $key = PlatformSetting::read(self::API_KEY);
        if ($key === null) {
            throw self::fail('Fetching details from a GSTIN is not set up yet. Please fill in the details yourself.', 'GSTIN_LOOKUP_OFF');
        }
        // The super admin can still test the service while it is off for everyone.
        if (! $user->isSuperAdmin() && ! $this->isAvailable($user)) {
            throw self::fail('Fetching details from a GSTIN is turned off. Please fill in the details yourself.', 'GSTIN_LOOKUP_OFF');
        }

        $state = State::query()->where('gst_code', substr($gstin, 0, 2))->first();
        $provider = $this->provider();
        $cacheKey = "gstin-lookup:{$provider->value}:{$gstin}";
        /** @var array<string, mixed>|null $details */
        $details = Cache::get($cacheKey);
        if ($details === null) {
            $this->countAgainstLimits($user);
            $details = $this->requestWithBackup($provider, $key, $gstin, $state?->name)->toArray($state?->id);
            Cache::put($cacheKey, $details, now()->addDays(self::CACHE_DAYS));
        }

        return $details;
    }

    /** Keeps one subscriber from using up the platform's shared daily allowance. */
    private function countAgainstLimits(User $user): void
    {
        $account = $user->contextAccount();
        $who = $account !== null ? 'account:'.$account->id : 'user:'.$user->id;
        foreach (['minute' => [self::PER_MINUTE, 60], 'day' => [self::PER_DAY, 86400]] as $name => [$max, $seconds]) {
            if (! RateLimiter::attempt("gstin-lookup:{$name}:{$who}", $max, fn () => true, $seconds)) {
                throw self::fail($name === 'minute'
                    ? 'Too many GSTIN lookups. Wait a minute and try again.'
                    : 'You have reached today\'s limit of GSTIN lookups. Please fill in the details yourself.', 'GSTIN_LOOKUP_LIMIT');
            }
        }
    }

    /**
     * GST Return Status often has no copy yet of a business nobody asked about before. The same
     * RapidAPI key also opens GST Verification API, so that one is asked when the first can't answer.
     */
    private function requestWithBackup(GstinProvider $provider, string $key, string $gstin, ?string $stateName): GstinDetails
    {
        try {
            return $this->request($provider, $key, $gstin, $stateName);
        } catch (DomainException $first) {
            $backup = $provider->backup();
            if ($backup === null || $first->errorCode === 'GSTIN_NOT_FOUND') {
                throw $first;
            }
            try {
                return $this->request($backup, $key, $gstin, $stateName);
            } catch (DomainException $second) {
                // The backup knowing there is no such business beats "try again"; its other failures say nothing new.
                throw $second->errorCode === 'GSTIN_NOT_FOUND' ? $second : $first;
            }
        }
    }

    private function request(GstinProvider $provider, string $key, string $gstin, ?string $stateName): GstinDetails
    {
        try {
            $response = Http::withHeaders($provider->headers($key))->acceptJson()
                ->connectTimeout(5)->timeout(15)->withoutRedirecting()->get($provider->url($gstin));
        } catch (ConnectionException) {
            Log::warning('GSTIN lookup: no connection', ['provider' => $provider->value]);

            throw self::unavailable();
        }

        $body = $response->json();
        $status = $response->status();
        if ($status === 202) {
            // Jamku has no copy of this business yet and is now collecting it.
            throw self::fail('The GST lookup service is collecting this business\'s details. Try again in a minute.', 'GSTIN_LOOKUP_NOT_READY');
        }
        // RapidAPI also answers 404 when the service moved its address: that is not a wrong GSTIN.
        $moved = $status === 404 && is_array($body) && str_contains((string) json_encode($body['message'] ?? ''), 'does not exist');
        if (in_array($status, [400, 404, 422], true) && ! $moved) {
            Log::info('GSTIN lookup: not found', ['provider' => $provider->value, 'status' => $status]);

            throw self::notFound();
        }
        if (! $response->successful() || ! is_array($body)) {
            Log::warning('GSTIN lookup: refused', ['provider' => $provider->value, 'status' => $status]);

            throw match ($status) {
                401, 403 => self::fail('The GST lookup service did not accept the API key. Please fill in the details yourself.', 'GSTIN_LOOKUP_UNAVAILABLE'),
                402, 429 => self::fail('The GST lookup allowance is used up for now. Please fill in the details yourself.', 'GSTIN_LOOKUP_UNAVAILABLE'),
                default => self::unavailable(),
            };
        }

        return GstinDetails::fromResponse($provider, $gstin, $body, $stateName) ?? throw self::notFound();
    }

    private static function notFound(): DomainException
    {
        return self::fail('No business was found for this GSTIN. Check the number, or fill in the details yourself.', 'GSTIN_NOT_FOUND');
    }

    private static function unavailable(): DomainException
    {
        return self::fail('The GST lookup service is not responding. Try again later, or fill in the details yourself.', 'GSTIN_LOOKUP_UNAVAILABLE');
    }

    private static function fail(string $message, string $code): DomainException
    {
        return new DomainException($message, $code, ['gstin' => [$message]]);
    }
}
