<?php

declare(strict_types=1);

namespace App\Actions\WhatsApp;

use App\Domain\Exceptions\DomainException;
use App\Domain\WhatsApp\Channels;
use App\Models\User;
use App\Models\WhatsAppSetting;
use Illuminate\Support\Str;

/** Saves a company's WhatsApp settings (module 33). A secret left empty keeps the one already saved. */
final class WhatsAppSettingsActions
{
    public function __construct(private readonly Channels $channels) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'channel' => ['required', 'in:'.implode(',', array_keys(WhatsAppSetting::CHANNELS))],
            'phone_number_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'waba_id' => ['nullable', 'regex:/^\d{5,30}$/'],
            'display_phone' => ['nullable', 'string', 'max:30'],
            'access_token' => ['nullable', 'string', 'max:1000'],
            'app_secret' => ['nullable', 'string', 'max:200'],
            'reminders_auto' => ['boolean'],
            'remind_before_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'remind_on_due' => ['boolean'],
            'remind_after_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'bot_enabled' => ['boolean'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function save(array $data, User $user): WhatsAppSetting
    {
        $setting = WhatsAppSetting::query()->firstOrNew();
        $own = ($data['channel'] ?? 'shared') === 'own';
        if (! $own && $this->channels->shared() === null) {
            throw new DomainException('Aristo\'s WhatsApp number is not set up on this server yet. Choose your own number or ask Aristo support.', 'VALIDATION_FAILED', ['channel' => ['Aristo\'s number is not set up yet.']]);
        }

        $setting->fill(array_intersect_key($data, array_flip([
            'channel', 'phone_number_id', 'waba_id', 'display_phone', 'reminders_auto', 'remind_before_days', 'remind_on_due', 'remind_after_days', 'bot_enabled',
        ])));
        foreach (['access_token', 'app_secret'] as $secret) {
            if (trim((string) ($data[$secret] ?? '')) !== '') {
                $setting->{$secret} = trim((string) $data[$secret]);
            }
        }
        foreach (['remind_before_days', 'remind_after_days'] as $days) {
            $setting->{$days} = empty($data[$days]) ? null : (int) $data[$days];
        }

        if ($own) {
            $missing = array_filter(['phone_number_id' => 'Phone number ID', 'access_token' => 'Access token', 'app_secret' => 'App secret'], fn (string $f): bool => empty($setting->{$f}), ARRAY_FILTER_USE_KEY);
            if ($missing !== []) {
                throw new DomainException('Enter the '.strtolower(implode(', ', $missing)).' of your own number.', 'VALIDATION_FAILED',
                    array_map(fn (string $l): array => [$l.' is needed.'], $missing));
            }
            $setting->verify_token ??= Str::random(32);
            $setting->webhook_key ??= Str::random(40);
        }
        $setting->save();
        activity('company')->causedBy($user)->performedOn($setting)
            ->withProperties(['channel' => $setting->channel, 'reminders_auto' => $setting->reminders_auto, 'bot_enabled' => $setting->bot_enabled])
            ->log('WhatsApp settings saved');

        return $setting;
    }
}
