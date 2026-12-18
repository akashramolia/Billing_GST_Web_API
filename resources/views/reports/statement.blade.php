{{--
    Tally / Miracle T-format P&L and Balance Sheet (T-142). Shared by the web page and the PDF.
    Params: $st (meta.statement), $links (ledger id => url, optional).
--}}
@php($L = \App\Domain\Reports\StatementLayout::class)
@php($miracle = $st['format'] === 'miracle')
@php($pct = (bool) ($st['options']['percent'] ?? false))
@php($vertical = ($st['options']['layout'] ?? 'horizontal') === 'vertical')
@php($links = $links ?? [])
@php($span = ($miracle ? 2 : 3) + ($pct ? 1 : 0))
@php($cells = function (?array $c) use ($miracle, $pct, $L, $links) {
    if ($c === null) {
        return str_repeat('<td class="st-e"></td>', ($miracle ? 2 : 3) + ($pct ? 1 : 0));
    }
    $style = $c['style'] ?? 'line';
    $pad = 'padding-left:'.(6 + 14 * (int) ($c['indent'] ?? 0)).'px';
    $text = e($c['text'] ?? '');
    if (! empty($c['ledger_id']) && isset($links[$c['ledger_id']])) {
        $text = '<a class="st-a" href="'.e($links[$c['ledger_id']]).'">'.$text.'</a>';
    }
    $p = $pct ? '<td class="st-n st-p">'.(isset($c['pct']) && $c['pct'] !== null ? e($c['pct']).'%' : '').'</td>' : '';
    if ($miracle) {
        $amt = '<td class="st-n st-'.$style.'-a">'.e($L::fmt($c['inner'] ?? null)).'</td>';
        return $amt.$p.'<td class="st-t st-'.$style.'" style="'.$pad.'">'.$text.'</td>';
    }
    return '<td class="st-t st-'.$style.'" style="'.$pad.'">'.$text.'</td>'
        .'<td class="st-n st-in st-'.$style.'-a">'.e($L::fmt($c['inner'] ?? null)).'</td>'
        .'<td class="st-n st-out st-'.$style.'-a">'.e($L::fmt($c['outer'] ?? null)).'</td>'.$p;
})
<table class="st {{ $miracle ? 'st-miracle' : 'st-tally' }}">
    <thead>
        <tr>
            @foreach ($vertical ? ['Particulars'] : [$st['left_title'], $st['right_title']] as $h)
                @if ($miracle)
                    <th class="st-n">Amount</th>@if ($pct)<th class="st-n">%</th>@endif<th class="st-t {{ $loop->first ? '' : 'st-mid' }}">{{ $h }}</th>
                @else
                    <th class="st-t {{ $loop->first ? '' : 'st-mid' }}">{{ $h }}</th><th class="st-n" colspan="2">{{ $st['amount_label'] }}</th>@if ($pct)<th class="st-n">%</th>@endif
                @endif
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($L::sections($st) as $s)
            @if ($s['title'])
                <tr class="st-sec"><td colspan="{{ $vertical ? $span : 2 * $span }}">{{ $s['title'] }}</td></tr>
            @endif
            @foreach ($s['rows'] as [$a, $b])
                <tr>{!! $cells($a) !!}@unless ($vertical)<td class="st-gap"></td>{!! $cells($b) !!}@endunless</tr>
            @endforeach
            @unless ($vertical)
                <tr class="st-tot">
                    @foreach ($s['totals'] as $i => $t)
                        @if ($i === 1)<td class="st-gap"></td>@endif
                        @if ($miracle)
                            <td class="st-n">{{ $L::fmt($t) }}</td>@if ($pct)<td></td>@endif<td class="st-t">{{ $i === 0 ? '' : '' }}</td>
                        @else
                            <td class="st-t">Total</td><td></td><td class="st-n">{{ $L::fmt($t) }}</td>@if ($pct)<td></td>@endif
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
