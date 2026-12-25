<!DOCTYPE html>
<html><head><meta charset="utf-8">
<style>
    @page { margin: 24pt; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 9px; color: #111; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    .b td, .b th { border: 0.6px solid #444; padding: 4px 5px; vertical-align: top; text-align: left; }
    .b .num { text-align: right; }
    .l { color: #555; width: 24%; }
    h2 { font-size: 10px; margin: 12px 0 4px; }
</style></head>
<body>
<table><tr>
    <td>
        <div style="font-size:16px; font-weight:bold">e-Way Bill</div>
        <div style="font-size:13px; margin-top:6px"><b>{{ implode(' ', str_split((string) $e->number, 4)) }}</b></div>
        @if($e->status === 'cancelled')<div style="color:#b91c1c; font-weight:bold; margin-top:4px">CANCELLED on {{ $e->cancelled_at?->format('d-m-Y H:i') }}</div>@endif
    </td>
    <td style="width:96px"><img src="{{ $qr }}" style="width:92px; height:92px"></td>
</tr></table>

<table class="b" style="margin-top:6px">
    <tr><td class="l">Made on</td><td>{{ $e->generated_at?->format('d-m-Y h:i A') }}</td><td class="l">Valid until</td><td><b>{{ $e->valid_until?->format('d-m-Y h:i A') }}</b></td></tr>
    <tr><td class="l">Made by</td><td>{{ $inward ? $to['gstin'] : $from['gstin'] }}</td><td class="l">Distance</td><td>{{ $e->distance_km > 0 ? $e->distance_km.' km' : 'As per the portal' }}</td></tr>
    <tr><td class="l">Type</td><td>{{ $inward ? 'Inward' : 'Outward' }}, {{ $e->sub_type === 8 ? $e->sub_type_text : \App\Models\EwayBill::SUB_TYPES[$e->sub_type] ?? '' }}</td><td class="l">Document</td><td>{{ $v->voucher_type->label() }} {{ $docNo }} dt. {{ $v->date->format('d-m-Y') }}</td></tr>
</table>

<h2>Address details</h2>
<table class="b">
    <tr><th style="width:50%">From</th><th>To</th></tr>
    <tr>@foreach([$from, $to] as $p)<td><b>{{ $p['name'] }}</b><br>GSTIN: {{ $p['gstin'] }}<br>{{ $p['address'] }}</td>@endforeach</tr>
</table>

<h2>Goods</h2>
<table class="b">
    <tr><th>HSN</th><th>Product</th><th class="num">Quantity</th><th class="num">Taxable value</th><th class="num">GST %</th></tr>
    @foreach($items as $i)
        <tr><td>{{ $i->hsn_sac ?: $i->product?->hsn_sac }}</td><td>{{ $i->product->name ?? $i->description }}</td><td class="num">{{ rtrim(rtrim($i->qty, '0'), '.') }} {{ $i->unit?->code }}</td><td class="num">{{ $m($i->taxable_amount) }}</td><td class="num">{{ rtrim(rtrim($i->gst_rate, '0'), '.') }}</td></tr>
    @endforeach
    <tr><td colspan="3"><b>Total</b></td><td class="num"><b>{{ $m($v->taxable_total) }}</b></td><td></td></tr>
</table>
<table class="b" style="margin-top:-0.6px">
    <tr><td>CGST {{ $m($v->cgst_total) }}</td><td>SGST {{ $m($v->sgst_total) }}</td><td>IGST {{ $m($v->igst_total) }}</td><td class="num"><b>Bill amount ₹ {{ $m($v->grand_total) }}</b></td></tr>
</table>

<h2>Transport</h2>
<table class="b">
    <tr><td class="l">Transport by</td><td>{{ \App\Models\EwayBill::MODES[$e->transport_mode] }}</td><td class="l">Vehicle number</td><td><b>{{ $e->vehicle_no ?? '—' }}</b></td></tr>
    <tr><td class="l">Transporter</td><td>{{ implode(' ', array_filter([$e->transporter_name, $e->transporter_id])) ?: '—' }}</td><td class="l">Transport document</td><td>{{ $e->transport_doc_no ?? '—' }}@if($e->transport_doc_date) dt. {{ $e->transport_doc_date->format('d-m-Y') }}@endif</td></tr>
</table>
<p style="color:#555; font-size:8px">Printed from Aristo with the number received from the e-way bill portal. The bill can be checked on ewaybillgst.gov.in.</p>
</body></html>
