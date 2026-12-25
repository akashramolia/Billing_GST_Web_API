<x-filament-panels::page>
    @php($t = \App\Support\Ui\Themes::get(\App\Support\Ui\Themes::keyFor(auth()->user())))
    @php($r = $this->result())
    @php($meta = $r['meta'])
    @php($v = $this->view($r))
    @php($rows = $v['rows'])
    @php($meta['columns'] = array_values(array_filter($meta['columns'], fn ($c) => empty($c['print_only']))))
    @php($totals = $v['totals'])
    @php($links = $this->links($rows))
    @php($sortable = $this->sortable($r['rows'], $meta))
    @php($numeric = fn ($type) => in_array($type, ['money', 'qty', 'int'], true))
    @php($fmt = function ($v, $type) {
        if ($v === null || $v === '') return '';
        return match ($type) {
            'money' => \App\Support\Money::of((string) $v)->isZero() ? '–' : \App\Support\Money::format($v),
            'qty' => \App\Support\Money::of((string) $v)->isZero() ? '–' : rtrim(rtrim(\App\Support\Money::format($v, 3), '0'), '.'),
            'int' => (string) $v === '0' ? '–' : (string) $v,
            'date' => \Illuminate\Support\Carbon::parse($v)->format('d-m-Y'),
            default => is_array($v) ? (string) ($v['name'] ?? '') : (string) $v,
        };
    })
    @php($active = $this->activePreset())

    <style>
        .rpt { --p: {{ $t['primary'] }}; --navy: #0B1460; --acc: {{ $t['accent'] }}; --line: #e5e7eb; --soft: #F1F3FA; --mut: #64748b; --card: #fff; --zebra: #FAFBFD; --hover: #EEF0FF; --txt: #0f172a; }
        html.dark .rpt { --p: #8A93FF; --navy: #262626; --line: rgba(255,255,255,.1); --soft: rgba(255,255,255,.05); --mut: #a3a3a3; --card: #171717; --zebra: rgba(255,255,255,.02); --hover: rgba(255,255,255,.06); --txt: #f5f5f5; }
        .rpt-nar { color: var(--mut); font-size: 12px; overflow-wrap: anywhere; min-width: 200px; }
        .rpt td.one { white-space: nowrap; }
        html.dark .rpt-chip.on { color: #0A0A0A; }
        .rpt { display: flex; flex-direction: column; gap: 16px; color: var(--txt); }
        .rpt-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; }
        .rpt-crumb { font-size: 12px; color: var(--mut); }
        .rpt-crumb b { color: var(--p); font-weight: 500; }
        .rpt-title { font-size: 22px; font-weight: 700; letter-spacing: -.01em; margin-top: 2px; }
        .rpt-period { font-size: 13px; color: var(--mut); margin-top: 2px; }
        .rpt-fl { font-size: 13px; margin-top: 4px; color: var(--txt); }
        .rpt-fl span { color: var(--mut); }
        .rpt-btns { display: flex; gap: 8px; }
        .rpt-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--line); background: var(--card); border-radius: 8px; padding: 7px 13px; font-weight: 600; font-size: 13px; }
        .rpt-btn:hover { border-color: var(--p); color: var(--p); }
        .rpt-btn.xl { color: #15803d; }
        .rpt-btn.main { border-color: var(--p); color: var(--p); }
        .rpt-card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 1px 2px rgba(15,23,42,.04); }
        .rpt-filters { padding: 12px 14px; display: flex; flex-direction: column; gap: 10px; }
        .rpt-chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .rpt-chip { padding: 5px 12px; border-radius: 999px; border: 1px solid var(--line); font-size: 12px; color: var(--mut); background: var(--card); cursor: pointer; }
        .rpt-chip:hover { border-color: var(--p); color: var(--p); }
        .rpt-chip.on { background: var(--p); border-color: var(--p); color: #fff; }
        .rpt-tbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 14px; border-bottom: 1px solid var(--line); flex-wrap: wrap; }
        .rpt-tbar .c { color: var(--mut); font-size: 13px; }
        .rpt-search { border: 1px solid var(--line); border-radius: 8px; padding: 6px 10px; width: 240px; font-size: 13px; background: transparent; }
        .rpt-scroll { overflow: auto; max-height: calc(100vh - 220px); }
        .rpt-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 13px; font-variant-numeric: tabular-nums; }
        .rpt-table th { position: sticky; top: 0; z-index: 1; background: var(--soft); backdrop-filter: blur(6px); color: var(--mut); font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; padding: 10px 14px; text-align: left; border-bottom: 1px solid var(--line); white-space: nowrap; }
        html:not(.dark) .rpt-table th { background: #F1F3FA; }
        .rpt-table th.sort { cursor: pointer; }
        .rpt-table th.sort:hover { color: var(--p); }
        .rpt-table td { padding: 9px 14px; border-bottom: 1px solid var(--line); }
        .rpt-table tbody tr:nth-child(even) td { background: var(--zebra); }
        .rpt-table tbody tr:hover td { background: var(--hover); }
        .rpt-table .n { text-align: right; white-space: nowrap; }
        .rpt-table .z { color: #cbd5e1; }
        .rpt-table .neg { color: #dc2626; }
        .rpt-table .b { font-weight: 700; }
        .rpt-table a.lnk { color: var(--p); font-weight: 600; }
        .rpt-table a.lnk:hover { text-decoration: underline; }
        .rpt-table tfoot td { position: sticky; bottom: 0; background: var(--navy); color: #fff; font-weight: 700; padding: 11px 14px; border: 0; white-space: nowrap; }
        @media (max-width: 1500px) { .rpt-table th, .rpt-table td, .rpt-table tfoot td { padding-left: 8px; padding-right: 8px; } }
        .rpt-extra { display: flex; flex-wrap: wrap; gap: 24px; padding: 12px 16px; font-size: 13px; border-top: 1px solid var(--line); }
        .rpt-extra span { color: var(--mut); }
        .rpt-pick { padding: 12px 14px; display: flex; flex-direction: column; gap: 10px; }
        .rpt-pick-row { display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; }
        .rpt-pick-name { display: inline-flex; align-items: center; gap: 6px; min-width: 150px; font-size: 12px; font-weight: 700; color: var(--txt); }
        .rpt-pick-name i { width: 7px; height: 7px; border-radius: 999px; background: var(--p); display: inline-block; }
        .rpt-pick .rpt-chip { font-size: 12.5px; color: var(--txt); }
        .rpt-pick .rpt-chip.on { color: #fff; }
        .rpt-notes { border-left: 3px solid var(--acc); padding: 4px 12px; font-size: 13px; overflow-wrap: anywhere; }
        .rpt-empty { padding: 40px; text-align: center; color: var(--mut); }
        /* Tally / Miracle T statement (T-142) */
        .rpt .st { width: 100%; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums; }
        .rpt .st th { background: var(--soft); color: var(--mut); font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .rpt .st td { padding: 4px 8px; vertical-align: top; }
        .rpt .st .st-t { text-align: left; }
        .rpt .st .st-n { text-align: right; white-space: nowrap; }
        .rpt .st .st-mid { border-left: 1px solid var(--line); }
        .rpt .st .st-head, .rpt .st .st-head-a, .rpt .st .st-result, .rpt .st .st-result-a, .rpt .st .st-side { font-weight: 700; }
        .rpt .st .st-side { color: var(--p); padding-top: 12px; text-transform: uppercase; font-size: 12px; }
        .rpt .st .st-subtotal, .rpt .st .st-subtotal-a { font-weight: 700; border-top: 1px solid var(--line); }
        .rpt .st .st-sub, .rpt .st .st-sub-a { font-style: italic; }
        .rpt .st .st-line, .rpt .st .st-line-a { color: var(--txt); }
        .rpt .st-tally .st-in { color: var(--mut); }
        .rpt .st-miracle .st-total-a { font-weight: 700; border-top: 1px solid var(--txt); }
        .rpt .st .st-total { color: var(--mut); font-style: italic; }
        .rpt .st .st-p { color: var(--mut); font-size: 12px; }
        .rpt .st .st-sec td { background: var(--soft); font-weight: 700; color: var(--p); padding: 8px; }
        .rpt .st .st-tot td { background: var(--navy); color: #fff; font-weight: 700; padding: 10px 8px; }
        .rpt .st a.st-a { color: var(--p); }
        .rpt .st a.st-a:hover { text-decoration: underline; }
        .rpt .st-note { padding: 8px 12px; font-size: 12px; color: var(--mut); }
    </style>

    <div class="rpt">
        <div class="rpt-head">
            <div>
                <div class="rpt-crumb">{{ $this->menuName() }} › <b>{{ $this->sectionName() }}</b></div>
                <div class="rpt-title">{{ $meta['title'] ?? '' }}</div>
                @if (! empty($meta['filters']['from']))
                    <div class="rpt-period">
                        {{ \Illuminate\Support\Carbon::parse($meta['filters']['from'])->format('j M Y') }} – {{ \Illuminate\Support\Carbon::parse($meta['filters']['to'])->format('j M Y') }}
                        · {{ \Filament\Facades\Filament::getTenant()?->name }}
                        @if (\Filament\Facades\Filament::getTenant()?->gstin) · GSTIN {{ \Filament\Facades\Filament::getTenant()->gstin }} @endif
                    </div>
                @endif
                @if (! $r['error'] && ! empty($meta['filter_labels']))
                    <div class="rpt-fl">
                        @foreach ($meta['filter_labels'] as $fl)
                            <span>{{ $fl['label'] }}:</span> <b>{{ $fl['value'] }}</b>@if (! $loop->last) · @endif
                        @endforeach
                    </div>
                @endif
            </div>
            <div class="rpt-btns">
                @if ($main = $this->mainButton())
                    <a class="rpt-btn main" href="{{ $main['url'] }}"><x-filament::icon :icon="$main['icon']" class="h-4 w-4" /> {{ $main['label'] }}</a>
                @endif
                @if ($this instanceof \App\Filament\App\Pages\GstReports && $this->statementKind() !== null)
                    {{ $this->uploadStatementAction }}
                @endif
                @if ($this->hasPortalFile() && ! $r['error'])
                    <a class="rpt-btn main" href="{{ $this->exportUrl('json') }}"><x-filament::icon icon="heroicon-o-arrow-down-tray" class="h-4 w-4" /> JSON for GST portal</a>
                @endif
                <a class="rpt-btn" href="{{ $this->exportUrl('pdf', true) }}" target="_blank"><x-filament::icon icon="heroicon-o-printer" class="h-4 w-4" /> Print</a>
                <a class="rpt-btn" href="{{ $this->exportUrl('pdf') }}"><x-filament::icon icon="heroicon-o-document-arrow-down" class="h-4 w-4" /> PDF</a>
                <a class="rpt-btn xl" href="{{ $this->exportUrl('xlsx') }}"><x-filament::icon icon="heroicon-o-table-cells" class="h-4 w-4" /> Excel</a>
            </div>
        </div>

        @php($dots = [$t['primary'], '#0E9F6E', '#7C3AED', $t['accent'], '#0E7490'])
        @if ($this->pickerGroups() !== [])
        <div class="rpt-card rpt-pick">
            @foreach ($this->pickerGroups() as $group => $reports)
                <div class="rpt-pick-row">
                    <span class="rpt-pick-name"><i style="background: {{ $dots[$loop->index % 5] }}"></i>{{ $group }}</span>
                    <div class="rpt-chips">
                        @foreach ($reports as $key => $title)
                            <button type="button" wire:click="pickReport('{{ $key }}')" class="rpt-chip {{ $this->reportKey() === $key ? 'on' : '' }}">{{ $title }}</button>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
        @endif

        <div class="rpt-card rpt-filters">
            {{ $this->form }}
            @if ($this->presets() !== [])
            <div class="rpt-chips">
                @foreach ($this->presets() as $key => $label)
                    <button type="button" wire:click="preset('{{ $key }}')" class="rpt-chip {{ $active === $key ? 'on' : '' }}">{{ $label }}</button>
                @endforeach
            </div>
            @endif
        </div>

        @if (! empty($meta['notes']))
            <div class="rpt-notes">
                @foreach ($meta['notes'] as $note)
                    <div>{{ $note }}</div>
                @endforeach
            </div>
        @endif

        <div class="rpt-card" style="overflow:hidden">
            @if ($r['error'])
                <div class="rpt-empty" style="color:#dc2626">{{ $r['error'] }}</div>
            @elseif (! empty($meta['statement']))
                <div class="rpt-tbar">
                    <div class="c">{{ \App\Domain\Reports\FinalStatement::FORMATS[$meta['statement']['format']] }} · {{ $meta['statement']['amount_label'] }} · click a ledger to open it</div>
                </div>
                <div class="rpt-scroll">
                    @include('reports.statement', ['st' => $meta['statement'], 'links' => $this->statementLinks($meta['statement'])])
                </div>
            @else
                <div class="rpt-tbar">
                    <div class="c">
                        {{ count($rows) }} {{ \Illuminate\Support\Str::plural('row', count($rows)) }}@if ($v['filtered']) of {{ count($r['rows']) }}@endif
                        @if ($links !== []) · click a row to open it @endif
                    </div>
                    <input type="search" class="rpt-search" placeholder="Search…" wire:model.live.debounce.300ms="search">
                </div>
                @if (count($rows) === 0)
                    <div class="rpt-empty">{{ $v['filtered'] ? 'Nothing matches your search.' : 'No entries for this period.' }}</div>
                @else
                    <div class="rpt-scroll">
                        <table class="rpt-table">
                            <thead>
                                <tr>
                                    @foreach ($meta['columns'] as $c)
                                        <th class="{{ $numeric($c['type']) ? 'n' : '' }} {{ $sortable ? 'sort' : '' }}" @if ($sortable) wire:click="sortBy('{{ $c['key'] }}')" @endif>
                                            {{ $c['label'] }}@if ($this->sort === $c['key']) {{ $this->dir === 'asc' ? '↑' : '↓' }}@endif
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $i => $row)
                                    @php($bold = (isset($row['level']) && $row['level'] === 0) || in_array($row['kind'] ?? null, ['group', 'result'], true) || ! empty($row['_bold']))
                                    <tr style="{{ $bold ? 'font-weight:600;' : '' }}{{ isset($links[$i]) ? 'cursor:pointer;' : '' }}" @if (isset($links[$i])) onclick="window.location=@js($links[$i])" @endif>
                                        @foreach ($meta['columns'] as $c)
                                            @php($val = $row[$c['key']] ?? null)
                                            @php($txt = $fmt($val, $c['type']))
                                            <td class="{{ $numeric($c['type']) ? 'n' : '' }} {{ $c['type'] === 'date' || in_array($c['key'], ['voucher_no', 'voucher_number', 'bill_no', 'status'], true) ? 'one' : '' }} {{ $txt === '–' ? 'z' : '' }} {{ $numeric($c['type']) && is_numeric($val) && (float) $val < 0 ? 'neg' : '' }} {{ in_array($c['key'], \App\Domain\Reports\ReportSummary::MAIN, true) && $numeric($c['type']) ? 'b' : '' }}"
                                                @if ($loop->first && isset($row['level'])) style="padding-left:{{ 14 + 18 * (int) $row['level'] }}px" @endif>
                                                @if ($loop->first && isset($links[$i]))
                                                    <a class="lnk" href="{{ $links[$i] }}">{{ $txt }}</a>
                                                @else
                                                    {{ $txt }}
                                                    @if ($c['key'] === 'supplier' && $this->isReturn())
                                                        <div class="rpt-nar" style="min-width:0">{{ $row['gstin'] ?? '' }}</div>
                                                    @endif
                                                    @if ($c['key'] === 'particulars' && $this->reportKey() === 'bank-book' && ! empty($row['narration']))
                                                        <div class="rpt-nar">{{ $row['narration'] }}</div>
                                                    @endif
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                            @if (! empty($totals))
                                <tfoot>
                                    <tr>
                                        @foreach ($meta['columns'] as $i => $c)
                                            <td class="{{ $numeric($c['type']) ? 'n' : '' }}">
                                                @if ($i === 0)
                                                    Total{{ $v['filtered'] ? ' (search)' : '' }}
                                                @elseif (isset($totals[$c['key']]) && is_scalar($totals[$c['key']]))
                                                    {{ $fmt($totals[$c['key']], $c['type']) }}
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                    @php($shown = collect($meta['summary'] ?? [])->pluck('key')->all())
                    @php($extra = collect($meta['totals'] ?? [])->reject(fn ($val, $k) => collect($meta['columns'])->pluck('key')->contains($k) || in_array($k, $shown, true) || is_array($val) || str_ends_with((string) $k, '_label')))
                    @if ($extra->isNotEmpty())
                        <div class="rpt-extra">
                            @foreach ($extra as $k => $val)
                                <div><span>{{ \Illuminate\Support\Str::headline($k) }}:</span> <b>{{ is_int($val) || ctype_digit((string) $val) ? $val : (is_numeric($val) ? \App\Support\Money::format($val) : $val) }}</b></div>
                            @endforeach
                        </div>
                    @endif
                @endif
            @endif
        </div>
    </div>
</x-filament-panels::page>
