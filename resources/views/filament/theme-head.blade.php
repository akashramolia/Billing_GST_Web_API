@php($t = \App\Support\Ui\Themes::get(\App\Support\Ui\Themes::keyFor(auth()->user())))
{{-- Brand touches per theme (users.theme). Colours from config billing.themes. --}}
<style>
    /* Light: white bar with a thin line, brand colour on the name and icons only (Akash 25 Dec: the blue bar looked old). */
    .fi-topbar > nav, .fi-topbar { background-color: {{ $t['dark'] ? $t['bar'] : '#fff' }} !important; }
    .fi-topbar > nav, .fi-topbar { box-shadow: 0 1px 0 {{ $t['dark'] ? 'rgba(255,255,255,.08)' : '#E5E7EB' }} !important; }
    .fi-topbar .fi-logo, .fi-sidebar .fi-logo { color: {{ $t['dark'] ? '#fff' : $t['primary'] }} !important; font-weight: 800; letter-spacing: -.02em; }
    .fi-topbar .fi-icon-btn { color: {{ $t['dark'] ? '#E5E7EB' : '#475569' }} !important; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { box-shadow: inset 3px 0 0 {{ $t['accent'] }}; }
    @if ($t['dark'])
        html.dark .fi-body, html.dark .fi-main-ctn { background-color: {{ $t['surface'] }}; }
        html.dark .fi-sidebar { background-color: {{ $t['bar'] }}; }
        html.dark .fi-topbar > nav, html.dark .fi-sidebar { border-color: rgba(255,255,255,.08) !important; }
    @else
        .fi-body { background-color: {{ $t['surface'] }}; }
    @endif

    /* Company menu (filament/app/menu). Each heading has its own colour in --am: icon, line and dots only, no filled boxes. */
    .fi-sidebar-nav:has(.am) { padding: 12px 10px 24px; row-gap: 0; }
    .fi-sidebar-nav:has(.am) > .fi-sidebar-nav-groups { display: none; }
    html:not(.dark) .fi-sidebar:has(.am) { background: #fff; border-inline-end: 1px solid #E5E7EB; }
    .fi-sidebar:has(.am) .fi-sidebar-header-controls { padding-inline: 4px; }
    .am { display: flex; flex-direction: column; --am-ink: {{ $t['dark'] ? '#E5E7EB' : '#1E293B' }}; --am-soft: {{ $t['dark'] ? '#A1A1AA' : '#475569' }}; --am-line: {{ $t['dark'] ? 'rgba(255,255,255,.12)' : '#E2E8F0' }}; --am-hover: {{ $t['dark'] ? 'rgba(255,255,255,.05)' : '#F5F6FA' }}; }
    .am-node, .am-hits li { --am-c: {{ $t['dark'] ? 'color-mix(in srgb, var(--am) 55%, #fff)' : 'var(--am)' }}; }
    .am-find { order: -1; position: relative; margin: 0 2px 10px; }
    .am-find svg { position: absolute; inset-inline-start: 11px; top: 10px; width: 16px; height: 16px; color: #94A3B8; }
    .am-find input { width: 100%; height: 36px; padding: 0 10px 0 34px; border: 1px solid var(--am-line); border-radius: 10px; background: transparent; color: var(--am-ink); font-size: 13px; outline: none; }
    .am-find input:focus { border-color: {{ $t['dark'] ? '#A1A1AA' : $t['primary'] }}; }
    .am-list { display: flex; flex-direction: column; gap: 1px; }
    .am-1 { gap: 3px; }
    .am-row { display: flex; align-items: center; width: 100%; gap: 9px; padding: 6px 8px; border: 1px solid transparent; border-radius: 9px; text-align: start; font-size: 13.5px; line-height: 1.35; color: var(--am-soft); transition: background-color .12s, color .12s, border-color .12s; }
    .am-row:hover { background: var(--am-hover); color: var(--am-ink); }
    .am-row:focus-visible { outline: 2px solid var(--am-c); outline-offset: -2px; }
    .am-label { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    .am-1 > .am-node > .am-row { gap: 11px; padding: 6px 8px; font-size: 14px; font-weight: 600; color: var(--am-ink); }
    .am-1 > .am-node > .am-row.am-open, .am-1 > .am-node > .am-row.am-on { border-color: color-mix(in srgb, var(--am-c) 35%, transparent); }
    .am-1 > .am-node > .am-row.am-open .am-label, .am-1 > .am-node > .am-row.am-on .am-label { color: var(--am-c); }
    .am-icon { display: grid; place-items: center; flex: none; width: 30px; height: 30px; border: 1px solid color-mix(in srgb, var(--am-c) 30%, transparent); border-radius: 9px; color: var(--am-c); }
    .am-icon svg { width: 17px; height: 17px; }
    .am-dot { flex: none; width: 6px; height: 6px; margin-inline: 2px; border-radius: 99px; border: 1.5px solid color-mix(in srgb, var(--am-c) 60%, transparent); }
    .am-on > .am-dot { background: var(--am-c); border-color: var(--am-c); }
    .am-2 .am-branch { font-weight: 600; color: var(--am-ink); }
    .am-arrow { flex: none; width: 7px; height: 7px; margin-inline-end: 4px; border: solid currentColor; border-width: 0 1.75px 1.75px 0; opacity: .5; transform: rotate(-45deg); transition: transform .18s; }
    .am-open > .am-arrow { transform: rotate(45deg) translate(-1px, -1px); opacity: .9; }
    .am-1 > .am-node > .am-inside { margin-inline-start: 22px; padding: 3px 0 6px 9px; border-inline-start: 2px solid color-mix(in srgb, var(--am-c) 40%, transparent); }
    .am-2 .am-inside { margin-inline-start: 12px; padding-inline-start: 7px; border-inline-start: 1px solid var(--am-line); }
    .am-list:not(.am-1) .am-on { color: var(--am-c); font-weight: 600; box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--am-c) 35%, transparent); }
    .am-other { margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--am-line); }
    .am-hit { display: block; padding: 7px 10px; border-radius: 9px; font-size: 13.5px; font-weight: 600; color: var(--am-ink); border-inline-start: 2px solid var(--am-c); margin-bottom: 4px; }
    .am-hit:hover { background: var(--am-hover); }
    .am-hit small { display: block; font-size: 11.5px; font-weight: 400; color: var(--am-soft); }
    /* Narrow bar on a computer: icons only. */
    .fi-sidebar:not(.fi-sidebar-open) .am-label, .fi-sidebar:not(.fi-sidebar-open) .am-arrow { display: none; }
    .fi-sidebar:not(.fi-sidebar-open) .am-1 > .am-node > .am-row { justify-content: center; padding-inline: 0; border-color: transparent; }
    .fi-sidebar:not(.fi-sidebar-open) .fi-sidebar-nav:has(.am) { padding-inline: 6px; }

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
