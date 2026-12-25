@php($t = \App\Support\Ui\Themes::get(\App\Support\Ui\Themes::keyFor(auth()->user())))
{{-- Brand touches per theme (users.theme). Colours from config billing.themes. --}}
<style>
    .fi-topbar > nav, .fi-topbar { background-color: {{ $t['bar'] }} !important; }
    .fi-topbar, .fi-topbar .fi-icon-btn, .fi-topbar .fi-logo, .fi-topbar a, .fi-topbar button:not(.fi-dropdown-list-item) { color: #fff !important; }
    .fi-topbar .fi-input-wrp { background-color: rgba(255,255,255,.12) !important; border-color: rgba(255,255,255,.25) !important; }
    .fi-topbar .fi-input-wrp input, .fi-topbar .fi-input-wrp .fi-icon { color: #fff !important; }
    .fi-topbar .fi-input-wrp input::placeholder { color: rgba(255,255,255,.75) !important; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { box-shadow: inset 3px 0 0 {{ $t['accent'] }}; }
    @if ($t['dark'])
        html.dark .fi-body, html.dark .fi-main-ctn { background-color: {{ $t['surface'] }}; }
        html.dark .fi-sidebar { background-color: {{ $t['bar'] }}; }
        html.dark .fi-topbar > nav, html.dark .fi-sidebar { border-color: rgba(255,255,255,.08) !important; }
    @else
        .fi-body { background-color: {{ $t['surface'] }}; }
    @endif

    /* Sub-headings of the menu open and close (PanelMenu::folding). */
    .aristo-fold > .fi-sidebar-item-btn { cursor: pointer; }
    .aristo-fold > .fi-sidebar-item-btn::after { content: ''; width: 7px; height: 7px; margin-inline: auto 4px; flex: none; border: solid currentColor; border-width: 0 2px 2px 0; opacity: .5; transform: rotate(45deg) translate(-2px, -2px); transition: transform .15s; }
    .aristo-fold.aristo-open > .fi-sidebar-item-btn::after { transform: rotate(-135deg) translate(-2px, -2px); }
    .aristo-fold:not(.aristo-open) > .fi-sidebar-sub-group-items { display: none; }
    .fi-sidebar:not(.fi-sidebar-open) .aristo-fold > .fi-sidebar-item-btn::after { display: none; }

    /* Report-page look on every screen (Akash 18 Dec): white cards with thin borders, soft header rows,
       colour on icons, text and thin accents only. No box filled with colour. */
    html:not(.dark) .fi-section, html:not(.dark) .fi-ta-ctn, html:not(.dark) .fi-wi-stats-overview-stat, html:not(.dark) .fi-wi-chart .fi-section {
        background: #fff; border-radius: 12px; box-shadow: 0 1px 2px rgba(15,23,42,.04) !important; --tw-ring-color: #e5e7eb;
    }
    .fi-section-header-heading { font-weight: 700; display: flex; align-items: center; gap: 8px; }
    .fi-section-header-heading::before { content: ''; width: 8px; height: 8px; border-radius: 999px; background: {{ $t['primary'] }}; flex: none; }
    html:not(.dark) .fi-ta-header-cell { background: #F1F3FA; }
    .fi-ta-header-cell, .fi-ta-header-cell .fi-ta-header-cell-label { font-size: 11px !important; font-weight: 600 !important; text-transform: uppercase; letter-spacing: .04em; color: #64748b; }
    html:not(.dark) .fi-ta-row:nth-child(even), html:not(.dark) .fi-ta-row:nth-child(even) > td { background-color: #F8F9FD !important; }
    html:not(.dark) .fi-ta-row:hover, html:not(.dark) .fi-ta-row:hover > td { background-color: #EEF0FF !important; }
    html:not(.dark) .fi-ta-summary-row, html:not(.dark) .fi-ta-summary-row > td { background-color: #F5F6FF !important; font-weight: 700; color: #0B1460; box-shadow: inset 0 1.5px 0 {{ $t['primary'] }}; }
    .fi-wi-stats-overview-stat { border-left: 3px solid {{ $t['primary'] }}; }
    .fi-wi-stats-overview-stat-label { font-size: 12px; color: #64748b; }
    .fi-wi-stats-overview-stat-value { font-size: 1.45rem !important; color: {{ $t['dark'] ? '#fff' : '#0B1460' }}; }
    html:not(.dark) .fi-badge { background: transparent !important; box-shadow: inset 0 0 0 1px currentColor; }
    html:not(.dark) .fi-input-wrp { border-radius: 8px; }
    .fi-header-heading { font-weight: 700; letter-spacing: -.01em; }
</style>
