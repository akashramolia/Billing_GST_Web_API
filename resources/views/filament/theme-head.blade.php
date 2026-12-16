@php($t = \App\Support\Ui\Themes::get(\App\Support\Ui\Themes::keyFor(auth()->user())))
{{-- Brand touches per theme (users.theme). Colours from config billing.themes. --}}
<style>
    .fi-topbar > nav, .fi-topbar { background-color: {{ $t['dark'] ? '#0E1A73' : $t['primary'] }} !important; }
    .fi-topbar, .fi-topbar .fi-icon-btn, .fi-topbar .fi-logo, .fi-topbar a, .fi-topbar button:not(.fi-dropdown-list-item) { color: #fff !important; }
    .fi-topbar .fi-input-wrp { background-color: rgba(255,255,255,.12) !important; border-color: rgba(255,255,255,.25) !important; }
    .fi-topbar .fi-input-wrp input, .fi-topbar .fi-input-wrp .fi-icon { color: #fff !important; }
    .fi-topbar .fi-input-wrp input::placeholder { color: rgba(255,255,255,.75) !important; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { box-shadow: inset 3px 0 0 {{ $t['accent'] }}; }
    @if ($t['dark'])
        html.dark .fi-body, html.dark .fi-main-ctn { background-color: {{ $t['surface'] }}; }
        html.dark .fi-sidebar { background-color: #0E1A73; }
    @else
        .fi-body { background-color: {{ $t['surface'] }}; }
    @endif
</style>
