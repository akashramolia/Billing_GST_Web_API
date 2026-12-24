{{--
    Tally / Miracle T-format P&L and Balance Sheet (T-142). Shared by the web page and the PDF.
    Params: $st (meta.statement), $links (ledger id => url, optional),
    $pageHeader (PDF only: HTML of the company / title block, repeated at the top of every page, T-214).
--}}
@php($L = \App\Domain\Reports\StatementLayout::class)
@php($miracle = $st['format'] === 'miracle')
@php($pct = (bool) ($st['options']['percent'] ?? false))
@php($vertical = ($st['options']['layout'] ?? 'horizontal') === 'vertical')
@php($links = $links ?? [])
@php($span = ($miracle ? 2 : 3) + ($pct ? 1 : 0))
@php($cells = function (?array $c, bool $mid = false) use ($miracle, $pct, $L, $links) {
    // $mid: right-hand side; its first cell draws the middle line.
    $m = $mid ? ' st-mid' : '';
    if ($c === null) {
        return '<td class="st-e'.$m.'"></td>'.str_repeat('<td class="st-e"></td>', ($miracle ? 1 : 2) + ($pct ? 1 : 0));
    }
    $style = $c['style'] ?? 'line';
    $pad = 'padding-left:'.(6 + 14 * (int) ($c['indent'] ?? 0)).'px';
    $text = e($c['text'] ?? '');
    if (! empty($c['ledger_id']) && isset($links[$c['ledger_id']])) {
        $text = '<a class="st-a" href="'.e($links[$c['ledger_id']]).'">'.$text.'</a>';
    }
    $p = $pct ? '<td class="st-n st-p">'.(isset($c['pct']) && $c['pct'] !== null ? e($c['pct']).'%' : '').'</td>' : '';
    if ($miracle) {
        $amt = '<td class="st-n st-'.$style.'-a'.$m.'">'.e($L::fmt($c['inner'] ?? null)).'</td>';
        return $amt.$p.'<td class="st-t st-'.$style.'" style="'.$pad.'">'.$text.'</td>';
    }
    return '<td class="st-t st-'.$style.$m.'" style="'.$pad.'">'.$text.'</td>'
        .'<td class="st-n st-in st-'.$style.'-a">'.e($L::fmt($c['inner'] ?? null)).'</td>'
        .'<td class="st-n st-out st-'.$style.'-a">'.e($L::fmt($c['outer'] ?? null)).'</td>'.$p;
})
@php($side = $vertical ? 100 : 50)
@php($amtW = $vertical ? 18 : 13)
@php($pctW = $pct ? ($vertical ? 8 : 6) : 0)
@php($colW = $miracle ? [$amtW, ...($pct ? [$pctW] : []), $side - $amtW - $pctW] : [$side - 2 * $amtW - $pctW, $amtW, $amtW, ...($pct ? [$pctW] : [])])
{{-- Fixed column widths: each side is exactly half the page (Akash 18 Dec). --}}
<table class="st {{ $miracle ? 'st-miracle' : 'st-tally' }}" style="table-layout:fixed">
    <colgroup>
        @foreach ($vertical ? [0] : [0, 1] as $i)
            @foreach ($colW as $w)<col style="width:{{ $w }}%">@endforeach
        @endforeach
    </colgroup>
    <thead>
        @if (! empty($pageHeader))
            <tr><th class="st-ph" colspan="{{ $vertical ? $span : 2 * $span }}">{!! $pageHeader !!}</th></tr>
        @endif
        <tr>
            @foreach ($vertical ? ['Particulars'] : [$st['left_title'], $st['right_title']] as $h)
                @php($mh = $loop->first ? '' : ' st-mid')
                @if ($miracle)
                    <th class="st-n{{ $mh }}" style="width:{{ $amtW }}%">Amount</th>@if ($pct)<th class="st-n" style="width:{{ $pctW }}%">%</th>@endif<th class="st-t" style="width:{{ $side - $amtW - $pctW }}%">{{ $h }}</th>
                @else
                    <th class="st-t{{ $mh }}" style="width:{{ $side - 2 * $amtW - $pctW }}%">{{ $h }}</th><th class="st-n" colspan="2" style="width:{{ 2 * $amtW }}%">{{ $st['amount_label'] }}</th>@if ($pct)<th class="st-n" style="width:{{ $pctW }}%">%</th>@endif
                @endif
            @endforeach
        </tr>
    </thead>
    @if (! empty($pageHeader))
        {{-- dompdf runs the first page past its bottom margin when rows come straight after a repeated <thead>; this empty group stops that. --}}
        <tbody><tr><td colspan="{{ $vertical ? $span : 2 * $span }}" style="height:0; padding:0"></td></tr></tbody>
    @endif
    <tbody>
        @foreach ($L::sections($st) as $s)
            @if ($s['title'])
                <tr class="st-sec"><td colspan="{{ $vertical ? $span : 2 * $span }}">{{ $s['title'] }}</td></tr>
            @endif
            @foreach ($s['rows'] as [$a, $b])
                <tr>{!! $cells($a) !!}@unless ($vertical){!! $cells($b, true) !!}@endunless</tr>
            @endforeach
            @unless ($vertical)
                <tr class="st-tot">
                    @foreach ($s['totals'] as $i => $t)
                        @php($mt = $i === 1 ? ' st-mid' : '')
                        @if ($miracle)
                            <td class="st-n{{ $mt }}">{{ $L::fmt($t) }}</td>@if ($pct)<td></td>@endif<td class="st-t"></td>
                        @else
                            <td class="st-t{{ $mt }}">Total</td><td></td><td class="st-n">{{ $L::fmt($t) }}</td>@if ($pct)<td></td>@endif
                        @endif
                    @endforeach
                </tr>
            @endunless
        @endforeach
    </tbody>
</table>
@if (! empty($st['scale_label']))
    <div class="st-note">Amounts {{ $st['scale_label'] }}</div>
@endif
