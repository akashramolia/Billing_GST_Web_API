@php($inter = $v->is_interstate)
<table class="b">
    <thead>
    <tr style="background: {{ $accent ?? '#eee' }}">
        <th class="c" style="width:18px">#</th>
        <th>Description of Goods / Services</th>
        <th class="c">HSN/SAC</th>
        <th class="num">Qty</th>
        <th class="num">Rate</th>
        @if($showDiscount)<th class="num">Disc %</th>@endif
        <th class="num">Taxable</th>
        <th class="num">GST %</th>
        @if($inter)<th class="num">IGST</th>@else<th class="num">CGST</th><th class="num">SGST</th>@endif
        <th class="num">Amount</th>
    </tr>
    </thead>
    <tbody>
    @foreach($v->items as $i)
        <tr>
            <td class="c">{{ $loop->iteration }}</td>
            @php($pname = $i->product?->name)
            <td>@if($pname)<b>{{ $pname }}</b>@if($i->description && $i->description !== $pname)<br><span style="font-size:90%">{{ $i->description }}</span>@endif @else{{ $i->description }}@endif</td>
            <td class="c">{{ $i->hsn_sac }}</td>
            <td class="num">{{ rtrim(rtrim($i->qty, '0'), '.') }} {{ $i->unit?->code }}</td>
            <td class="num">{{ $m($i->rate) }}</td>
            @if($showDiscount)<td class="num">{{ $i->discount_pct }}</td>@endif
            <td class="num">{{ $m($i->taxable_amount) }}</td>
            <td class="num">{{ rtrim(rtrim($i->gst_rate, '0'), '.') }}%</td>
            @if($inter)<td class="num">{{ $m($i->igst_amount) }}</td>@else<td class="num">{{ $m($i->cgst_amount) }}</td><td class="num">{{ $m($i->sgst_amount) }}</td>@endif
            <td class="num">{{ $m($i->line_total) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
