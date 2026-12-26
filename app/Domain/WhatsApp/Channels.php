<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Models\Company;
use App\Models\WhatsAppSetting;
use App\Support\Tenancy\CurrentCompany;

/** Which number sends for a company, and which company a number belongs to (module 33). */
final class Channels
{
    public function __construct(private readonly CurrentCompany $current) {}

    /** Aristo's number from the server .env; null until it is set up there. */
    public function shared(): ?Channel
    {
        $id = trim((string) config('whatsapp.phone_number_id'));
        $token = trim((string) config('whatsapp.access_token'));

        return $id !== '' && $token !== '' ? new Channel($id, $token, null, config('whatsapp.display_phone')) : null;
    }

    public function setting(Company $company): ?WhatsAppSetting
    {
        return $this->current->runAs($company, fn (): ?WhatsAppSetting => WhatsAppSetting::query()->first());
    }

    /** The number this company sends from; null when it has not set WhatsApp up or the number is not ready. */
    public function forCompany(Company $company): ?Channel
    {
        $setting = $this->setting($company);
        if ($setting === null) {
            return null;
        }
        if ($setting->usesOwnNumber()) {
            return $setting->phone_number_id && $setting->access_token
                ? new Channel($setting->phone_number_id, $setting->access_token, $company->id, $setting->display_phone)
                : null;
        }

        return $this->shared();
    }

    /** The number a webhook event came in on, or null when it is none of ours. */
    public function byPhoneNumberId(string $phoneNumberId): ?Channel
    {
        $shared = $this->shared();
        if ($shared !== null && hash_equals($shared->phoneNumberId, $phoneNumberId)) {
            return $shared;
        }
        $setting = WhatsAppSetting::query()->withoutGlobalScope('company')
            ->where('channel', 'own')->where('phone_number_id', $phoneNumberId)->first();

        return $setting !== null && $setting->access_token
            ? new Channel($phoneNumberId, $setting->access_token, (int) $setting->company_id, $setting->display_phone)
            : null;
    }

    /**
     * App secret and verify token of a webhook: Aristo's app (no key) or a business's own app (its webhook key).
     *
     * @return array{secret: string, verify: string}|null
     */
    public function webhookSecrets(?string $key): ?array
    {
        if ($key === null) {
            $secret = (string) config('whatsapp.app_secret');
            $verify = (string) config('whatsapp.verify_token');
        } else {
            $setting = WhatsAppSetting::query()->withoutGlobalScope('company')->where('channel', 'own')->where('webhook_key', $key)->first();
            $secret = (string) $setting?->app_secret;
            $verify = (string) $setting?->verify_token;
        }

        return $secret !== '' && $verify !== '' ? ['secret' => $secret, 'verify' => $verify] : null;
    }
}
