@php($inter = $v->is_interstate)
<table class="b" style="margin-top:-0.6px">
    <tr>
        <td style="width:60%">
            <b>Amount in words:</b> {{ $words }}<br>
            @if($v->narration)<b>Narration:</b> {{ $v->narration }}<br>@endif
            <br>
            @if(count($hsn) && $v->voucher_type->hasItems() && $company->setting('show_hsn'))
                <table class="b" style="font-size:7.5px">
                    <tr style="background:#f3f3f3"><th>HSN/SAC</th><th class="num">Rate</th><th class="num">Taxable</th>@if($inter)<th class="num">IGST</th>@else<th class="num">CGST</th><th class="num">SGST</th>@endif</tr>
                    @foreach($hsn as $h)
                        <tr><td>{{ $h['hsn'] }}</td><td class="num">{{ rtrim(rtrim($h['rate'], '0'), '.') }}%</td><td class="num">{{ $m($h['taxable']) }}</td>@if($inter)<td class="num">{{ $m($h['igst']) }}</td>@else<td class="num">{{ $m($h['cgst']) }}</td><td class="num">{{ $m($h['sgst']) }}</td>@endif</tr>
                    @endforeach
                </table>
            @endif
        </td>
        <td>
            <table>
                <tr><td>Taxable Value</td><td class="num">{{ $m($v->taxable_total) }}</td></tr>
                @if($inter)
                    <tr><td>IGST</td><td class="num">{{ $m($v->igst_total) }}</td></tr>
                @else
                    <tr><td>CGST</td><td class="num">{{ $m($v->cgst_total) }}</td></tr>
                    <tr><td>SGST</td><td class="num">{{ $m($v->sgst_total) }}</td></tr>
                @endif
                @foreach($charges as $ch)
                    <tr><td>{{ $ch->description ?? $ch->ledger?->name }}</td><td class="num">{{ $m($ch->line_total) }}</td></tr>
                @endforeach
                <tr><td>Round Off</td><td class="num">{{ $m($v->round_off) }}</td></tr>
                <tr><td style="font-size:11px"><b>Grand Total</b></td><td class="num" style="font-size:11px"><b>₹ {{ $m($v->grand_total) }}</b></td></tr>
            </table>
        </td>
    </tr>
</table>
