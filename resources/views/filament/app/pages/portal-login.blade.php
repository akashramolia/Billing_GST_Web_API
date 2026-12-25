@php($login = $this->login())
<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Login details</x-slot>
        <x-slot name="description">{{ $this->hint() }}</x-slot>
        @if ($login)
            <dl style="display:grid; grid-template-columns:max-content 1fr; gap:8px 24px; margin:0; font-size:14px">
                <dt style="opacity:.7">User name</dt><dd style="margin:0; font-weight:600; overflow-wrap:anywhere">{{ $login->username }}</dd>
                <dt style="opacity:.7">Password</dt><dd style="margin:0">Saved. It is stored encrypted and can not be shown again.</dd>
                <dt style="opacity:.7">Last changed</dt><dd style="margin:0">{{ $login->updated_at?->format('d-m-Y h:i A') }}</dd>
            </dl>
        @else
            <p style="margin:0; font-size:14px">No login details are saved yet.</p>
        @endif
        <div style="display:flex; gap:10px; margin-top:20px; flex-wrap:wrap">
            {{ $this->saveLoginAction }}
            @if ($login){{ $this->removeLoginAction }}@endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
