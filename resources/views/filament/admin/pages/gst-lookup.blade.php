<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-magnifying-glass">
        <x-slot name="heading">{{ $keyHint === null ? 'Off: no API key yet' : ($isOn ? 'On' : 'Off') }}</x-slot>
        <x-slot name="description">
            When this is on, every GSTIN field on the web and in the app shows a "Fetch details" button that fills in the firm name, address, city, PIN code, state and PAN.
        </x-slot>
        <p><strong>Service:</strong> {{ $provider->label() }}</p>
        <p><strong>API key:</strong> {{ $keyHint ?? 'Not added' }}</p>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Where to get a key</x-slot>
        <ul>
            @foreach (\App\Domain\Gst\Lookup\GstinProvider::cases() as $p)
                <li><a href="{{ $p->signupUrl() }}" target="_blank" rel="noopener noreferrer" style="text-decoration: underline">{{ $p->label() }}</a></li>
            @endforeach
        </ul>
        <p>Each subscriber can make up to 30 lookups a day. Repeating the same GSTIN within 7 days does not use another one.</p>
        <p>To turn the lookup off for one subscriber only, open Subscribers and choose "Turn off GST lookup" there.</p>
    </x-filament::section>
</x-filament-panels::page>
