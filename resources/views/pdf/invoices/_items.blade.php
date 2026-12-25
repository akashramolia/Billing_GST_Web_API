{{-- Item table. The page header ($headerHtml) and the column titles are its <thead>, so dompdf repeats them on
     every page; the totals are its last row (#pdf-end), which sits on the page footer of the last page (T-214). --}}
@php
    $inter = $v->is_interstate;
    $ncols = 8 + ($showDiscount ? 1 : 0) + ($inter ? 1 : 2);
@endphp
<table id="pdf-items" class="b">
    <thead>
    <tr><th colspan="{{ $ncols }}" class="pdf-head">{!! $headerHtml !!}</th></tr>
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
    {{-- dompdf runs the first page past its bottom margin when the item rows come straight after <thead>; this empty group stops that. --}}
    <tbody><tr><td colspan="{{ $ncols }}" style="height:0; padding:0; border:none"></td></tr></tbody>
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
    @if((float) $f['filler'] > 0)
        <tr class="pdf-filler">@for($c = 0; $c < $ncols; $c++)<td @if($c === 0) style="height:{{ (float) $f['filler'] }}pt" @endif></td>@endfor</tr>
    @endif
    <tr id="pdf-end"><td colspan="{{ $ncols }}" class="pdf-end">@include('pdf.invoices._einvoice')@include('pdf.invoices._totals')</td></tr>
    </tbody>
</table>
