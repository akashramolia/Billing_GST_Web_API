<x-filament-panels::page>
    @if ($testNumbers !== [])
        <x-filament::section>
            <x-slot name="heading">Test mode</x-slot>
            <p style="margin:0;font-size:14px">This server sends WhatsApp messages only to {{ implode(', ', $testNumbers) }}. Messages to anyone else are listed as "Not sent".</p>
        </x-filament::section>
    @endif
    <x-filament::section>
        <x-slot name="heading">Number</x-slot>
        <x-slot name="description">Reminders and chat replies go out from this WhatsApp number.</x-slot>
        @if ($setting === null)
            <p style="margin:0;font-size:14px">WhatsApp is not set up for this company yet. Use "Set up WhatsApp" above.</p>
        @else
            <dl style="display:grid;grid-template-columns:max-content 1fr;gap:8px 24px;margin:0;font-size:14px">
                <dt style="opacity:.7">Send from</dt>
                <dd style="margin:0;font-weight:600">{{ \App\Models\WhatsAppSetting::CHANNELS[$setting->channel] ?? $setting->channel }}@if ($setting->usesOwnNumber() && $setting->display_phone) ({{ $setting->display_phone }})@elseif (! $setting->usesOwnNumber() && $sharedPhone) ({{ $sharedPhone }})@endif</dd>
                <dt style="opacity:.7">Status</dt>
                <dd style="margin:0"><span style="display:inline-block"><x-filament::badge :color="$ready ? 'success' : 'danger'">{{ $ready ? 'Ready' : 'Not ready' }}</x-filament::badge></span>
                    @unless ($ready)<span style="margin-left:6px">{{ $setting->usesOwnNumber() ? 'Enter the phone number ID and access token.' : 'Aristo\'s number is not set up on this server yet.' }}</span>@endunless
                </dd>
                @if ($setting->usesOwnNumber() && $webhookUrl)
                    <dt style="opacity:.7">Webhook URL</dt><dd style="margin:0;overflow-wrap:anywhere;font-family:monospace">{{ $webhookUrl }}</dd>
                    <dt style="opacity:.7">Verify token</dt><dd style="margin:0;overflow-wrap:anywhere;font-family:monospace">{{ $setting->verify_token }}</dd>
                    <dt style="opacity:.7"></dt><dd style="margin:0;opacity:.7">Paste both in Meta for Developers → your app → WhatsApp → Configuration, and subscribe to "messages".</dd>
                @endif
            </dl>
        @endif
    </x-filament::section>
    @if ($setting !== null)
        <x-filament::section>
            <x-slot name="heading">Payment reminders</x-slot>
            <x-slot name="description">The approved reminder message with the bill PDF and a "Pay now" button. Only for customers who agreed to WhatsApp messages.</x-slot>
            <p style="margin:0;font-size:14px">
                @if ($setting->reminders_auto)
                    Sent by themselves every day for unpaid bills:
                    {{ implode(', ', array_filter([
                        $setting->remind_before_days ? $setting->remind_before_days.' '.\Illuminate\Support\Str::plural('day', $setting->remind_before_days).' before the due date' : null,
                        $setting->remind_on_due ? 'on the due date' : null,
                        $setting->remind_after_days ? $setting->remind_after_days.' '.\Illuminate\Support\Str::plural('day', $setting->remind_after_days).' after the due date' : null,
                    ])) ?: 'no day is chosen' }}.
                @else
                    Only sent by hand: open a sales invoice and choose "Send WhatsApp reminder".
                @endif
            </p>
        </x-filament::section>
        <x-filament::section>
            <x-slot name="heading">Chat replies</x-slot>
            <p style="margin:0;font-size:14px">
                @if ($setting->bot_enabled)
                    On. A customer who writes BILL gets the latest bill, BALANCE the amount due with links to pay, LEDGER the statement of this year, and STOP or START turns reminders off or on.
                @else
                    Off. Messages from customers are listed below but not answered.
                @endif
            </p>
        </x-filament::section>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
