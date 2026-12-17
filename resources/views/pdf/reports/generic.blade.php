<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
@php($num = fn ($type) => in_array($type, ['money', 'qty', 'int'], true))
@php($fmt = function ($v, $type) {
    if ($v === null || $v === '') return '';
    return match ($type) {
        'money' => \App\Support\Money::of((string) $v)->isZero() ? '–' : \App\Support\Money::format($v),
        'qty' => \App\Support\Money::of((string) $v)->isZero() ? '–' : rtrim(rtrim(\App\Support\Money::format($v, 3), '0'), '.'),
        'int' => (string) $v === '0' ? '–' : (string) $v,
        'date' => \Carbon\Carbon::parse($v)->format('d-m-Y'),
        default => is_array($v) ? (string) ($v['name'] ?? '') : (string) $v,
    };
})
@php($tileValue = fn ($s) => match ($s['type']) {
    'money' => '₹ '.\App\Support\Money::format($s['value']),
    'qty' => rtrim(rtrim(\App\Support\Money::format($s['value'], 3), '0'), '.'),
    default => $s['value'],
})
@php($summary = $meta['summary'] ?? [])
@php($cols = $meta['columns'])
@php($from = ! empty($meta['filters']['from']) ? \Carbon\Carbon::parse($meta['filters']['from'])->format('d-m-Y') : null)
@php($to = ! empty($meta['filters']['to']) ? \Carbon\Carbon::parse($meta['filters']['to'])->format('d-m-Y') : null)
<style>
    @page { margin: 30px 34px 44px; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 8.5px; color: #1e293b; margin: 0; }
    .hdr { width: 100%; border-collapse: collapse; border-bottom: 2px solid #1B27C1; }
    .hdr td { vertical-align: bottom; padding: 0 0 7px; }
    .logo { max-height: 40px; max-width: 110px; margin-right: 8px; }
    .co { font-size: 15px; font-weight: bold; color: #0B1460; }
    .ad { color: #64748b; font-size: 8px; margin-top: 2px; line-height: 1.35; }
    .rt { text-align: right; }
    .rn { font-size: 13px; font-weight: bold; color: #1B27C1; text-transform: uppercase; }
    .pd { font-size: 8.5px; color: #334155; margin-top: 2px; }
    .kp { width: 100%; border-collapse: separate; border-spacing: 5px 0; margin: 10px -5px 10px; }
    .kp td { border: 0.75px solid #dfe3ee; padding: 6px 9px; background: #F8F9FD; vertical-align: top; }
    .kp .l { font-size: 7px; color: #64748b; text-transform: uppercase; letter-spacing: .3px; }
    .kp .v { font-size: 12px; font-weight: bold; color: #0B1460; margin-top: 2px; }
    .kp .s { font-size: 7px; color: #64748b; margin-top: 1px; }
    .kp td.hl { background: #1B27C1; border-color: #1B27C1; }
    .kp td.hl .l, .kp td.hl .s { color: #c7ccff; }
    .kp td.hl .v { color: #ffffff; }
    table.d { width: 100%; border-collapse: collapse; }
    table.d thead { display: table-header-group; }
    table.d th { background: #0B1460; color: #ffffff; font-size: 7.3px; font-weight: bold; text-transform: uppercase; padding: 5px 5px; text-align: left; }
    table.d td { padding: 4px 5px; border-bottom: 0.5px solid #e5e8f0; }
    table.d tr.even td { background: #F5F6FB; }
    table.d th.n, table.d td.n { text-align: right; white-space: nowrap; }
    table.d th.c, table.d td.c { text-align: center; width: 14px; }
    td.m { color: #94a3b8; }
    td.z { color: #b8c0d0; }
    td.neg { color: #dc2626; }
    td.b, tr.bold td { font-weight: bold; }
    tr { page-break-inside: avoid; }
    table.d tr.total td { font-weight: bold; background: #EEF0FF; border-top: 1.2px solid #1B27C1; border-bottom: 1.2px solid #1B27C1; padding: 6px 5px; color: #0B1460; }
    .ft { margin-top: 12px; width: 100%; border-collapse: collapse; font-size: 7.5px; color: #64748b; }
    .ft td { vertical-align: top; }
    .sig { text-align: right; color: #334155; font-size: 8px; }
    .extra { margin-top: 8px; font-size: 8px; }
    .extra span { color: #64748b; }
</style>
</head>
<body>
    <table class="hdr"><tr>
        <td>
            @if ($logo)<img src="{{ $logo }}" class="logo" style="float:left">@endif
            <div class="co">{{ $company->name }}</div>
            <div class="ad">
                @if ($address !== ''){{ $address }}<br>@endif
                @if ($company->gstin)GSTIN {{ $company->gstin }}@endif
                @if ($company->gstin && $company->state) · @endif
                @if ($company->state)State: {{ $company->state->name }} ({{ $company->state->gst_code }})@endif
            </div>
        </td>
        <td class="rt">
            <div class="rn">{{ $meta['title'] }}</div>
            <div class="pd">
                @if ($from)Period: {{ $from }} to {{ $to }}@elseif ($to)As on {{ $to }}@endif
                @if (! empty($meta['filters']['fy'])) · FY {{ $meta['filters']['fy'] }}@endif
            </div>
        </td>
    </tr></table>

    @if ($summary !== [])
        <table class="kp"><tr>
            @foreach ($summary as $i => $s)
                <td class="{{ $i === 0 ? 'hl' : '' }}" style="width: {{ floor(100 / count($summary)) }}%">
                    <div class="l">{{ $s['label'] }}</div>
                    <div class="v">{{ $tileValue($s) }}</div>
                    @if (! empty($s['sub']))<div class="s">{{ $s['sub'] }}</div>@endif
                </td>
            @endforeach
        </tr></table>
    @else
        <div style="height:10px"></div>
    @endif

    <table class="d">
        <thead><tr>
            <th class="c">#</th>
            @foreach ($cols as $c)
                <th class="{{ $num($c['type']) ? 'n' : '' }}">{{ $c['label'] }}</th>
            @endforeach
        </tr></thead>
        <tbody>
        @foreach ($rows as $i => $r)
            @php($bold = (isset($r['level']) && $r['level'] === 0) || in_array($r['kind'] ?? null, ['group', 'result'], true))
            <tr class="{{ $i % 2 === 1 ? 'even' : '' }} {{ $bold ? 'bold' : '' }}">
                <td class="c m">{{ $i + 1 }}</td>
                @foreach ($cols as $c)
                    @php($v = $r[$c['key']] ?? null)
                    @php($txt = $fmt($v, $c['type']))
                    <td class="{{ $num($c['type']) ? 'n' : '' }} {{ $txt === '–' ? 'z' : '' }} {{ $num($c['type']) && is_numeric($v) && (float) $v < 0 ? 'neg' : '' }} {{ in_array($c['key'], \App\Domain\Reports\ReportSummary::MAIN, true) && $num($c['type']) ? 'b' : '' }}"
                        @if ($loop->first && isset($r['level'])) style="padding-left: {{ 5 + 10 * (int) $r['level'] }}px" @endif>{{ $txt }}</td>
                @endforeach
            </tr>
        @endforeach
        @if (! empty($meta['totals']) && collect($cols)->contains(fn ($c) => isset($meta['totals'][$c['key']]) && is_scalar($meta['totals'][$c['key']])))
            <tr class="total">
                <td></td>
                @foreach ($cols as $c)
                    @php($t = $meta['totals'][$c['key']] ?? null)
                    <td class="{{ $num($c['type']) ? 'n' : '' }}">
                        @if ($loop->first)
                            TOTAL
                        @elseif (is_scalar($t))
                            {{ $fmt($t, $c['type']) }}
                        @endif
                    </td>
                @endforeach
            </tr>
        @endif
        </tbody>
    </table>

    @php($shown = collect($summary)->pluck('key')->all())
    @php($extra = collect($meta['totals'] ?? [])->reject(fn ($v, $k) => collect($cols)->pluck('key')->contains($k) || in_array($k, $shown, true) || is_array($v) || str_ends_with((string) $k, '_label')))
    @if ($extra->isNotEmpty())
        <div class="extra">
            @foreach ($extra as $k => $v)
                <span>{{ \Illuminate\Support\Str::headline($k) }}:</span> <b>{{ is_int($v) || ctype_digit((string) $v) ? $v : (is_numeric($v) ? \App\Support\Money::format($v) : $v) }}</b>@if (! $loop->last) &nbsp;·&nbsp; @endif
            @endforeach
        </div>
    @endif

    <table class="ft"><tr>
        <td>Amounts in ₹ · “–” means nil · {{ count($rows) }} {{ \Illuminate\Support\Str::plural('row', count($rows)) }}</td>
        <td class="sig">For {{ $company->name }}<br><br><br><br>Authorised signatory</td>
    </tr></table>
</body>
</html>
