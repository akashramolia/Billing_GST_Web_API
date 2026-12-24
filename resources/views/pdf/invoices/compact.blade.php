@php($f = ($frame ?? []) + ['footer' => 0, 'filler' => 0, 'footer_only' => false])
<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('pdf.invoices._styles')
<style>body { font-size: 7.5px } .h { font-size: 12px } @page { margin: 9pt 10.5pt {{ 9 + $f['footer'] }}pt 10.5pt; }</style></head>
<body>
@if($f['footer_only'])
@include('pdf.invoices._footer')
@else
@if($v->isCancelled())<div class="wm" style="font-size:40px">CANCELLED</div>@endif
@include('pdf.invoices._footer')
@php(ob_start())
<table class="b">
    <tr>
        <td><div class="h">{{ $company->name }}</div>
            {{ $company->address }}@if($company->city), {{ $company->city }}@endif · {{ $company->state?->name }} ({{ $company->state?->gst_code }})
            @if($company->gstin)<br>GSTIN: <b>{{ $company->gstin }}</b>@endif @if($company->mobile) · {{ $company->mobile }}@endif</td>
        <td class="num" style="width:120px"><span class="title" style="font-size:10px">{{ $title }}</span><br>{{ $copy }}</td>
    </tr>
</table>
@include('pdf.invoices._parties')
@php($headerHtml = ob_get_clean())
@include('pdf.invoices._items', ['accent' => '#eee'])
@endif
</body></html>
