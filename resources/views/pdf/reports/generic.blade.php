<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 9px; color: #111; }
    h1 { font-size: 14px; margin: 0; }
    .sub { color: #555; margin: 2px 0 8px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 0.5px solid #999; padding: 3px 4px; }
    th { background: #eee; text-align: left; }
    td.num, th.num { text-align: right; }
    tr.total td { font-weight: bold; background: #f5f5f5; }
    tr.k-group td, tr.k-result td { font-weight: bold; }
</style>
</head>
<body>
    <h1>{{ $company->name }}</h1>
    <div class="sub">{{ $meta['title'] }} &middot;
        @if(!empty($meta['filters']['from'])) {{ \Carbon\Carbon::parse($meta['filters']['from'])->format('d-m-Y') }} to @endif
        {{ !empty($meta['filters']['to']) ? \Carbon\Carbon::parse($meta['filters']['to'])->format('d-m-Y') : '' }}
        @if($company->gstin) &middot; GSTIN {{ $company->gstin }} @endif
    </div>
    <table>
        <thead><tr>
            @foreach($meta['columns'] as $c)
                <th class="{{ in_array($c['type'], ['money','qty','int']) ? 'num' : '' }}">{{ $c['label'] }}</th>
            @endforeach
        </tr></thead>
        <tbody>
        @foreach($rows as $r)
            <tr class="k-{{ $r['kind'] ?? 'line' }}">
                @foreach($meta['columns'] as $c)
                    @php($v = $r[$c['key']] ?? null)
                    <td class="{{ in_array($c['type'], ['money','qty','int']) ? 'num' : '' }}" @if($loop->first && isset($r['level'])) style="padding-left: {{ 4 + 10 * $r['level'] }}px" @endif>
                        @if($v === null) @elseif($c['type'] === 'money') {{ \App\Support\Money::format($v) }}
                        @elseif($c['type'] === 'date') {{ \Carbon\Carbon::parse($v)->format('d-m-Y') }}
                        @else {{ $v }} @endif
                    </td>
                @endforeach
            </tr>
        @endforeach
        @if(!empty($meta['totals']))
            <tr class="total">
                @foreach($meta['columns'] as $c)
                    @php($t = $meta['totals'][$c['key']] ?? null)
                    <td class="{{ in_array($c['type'], ['money','qty','int']) ? 'num' : '' }}">
                        @if($loop->first) Total @elseif(is_scalar($t) && $c['type'] === 'money') {{ \App\Support\Money::format($t) }} @elseif(is_scalar($t)) {{ $t }} @endif
                    </td>
                @endforeach
            </tr>
        @endif
        </tbody>
    </table>
    <div class="sub" style="margin-top:6px">Generated {{ now()->format('d-m-Y H:i') }} &middot; Aristo: Billing &amp; GST</div>
</body>
</html>
