<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('pdf.invoices._styles')
<style>body { font-size: 7.5px } .h { font-size: 12px } @page { margin: 12px 14px; }</style></head>
<body>
@if($v->isCancelled())<div class="wm" style="font-size:40px">CANCELLED</div>@endif
<table class="b">
    <tr>
        <td><div class="h">{{ $company->name }}</div>
            {{ $company->address }}@if($company->city), {{ $company->city }}@endif · {{ $company->state?->name }} ({{ $company->state?->gst_code }})
            @if($company->gstin)<br>GSTIN: <b>{{ $company->gstin }}</b>@endif @if($company->mobile) · {{ $company->mobile }}@endif</td>
        <td class="num" style="width:120px"><span class="title" style="font-size:10px">{{ $title }}</span><br>{{ $copy }}</td>
    </tr>
</table>
@include('pdf.invoices._parties')
@include('pdf.invoices._items', ['accent' => '#eee'])
@include('pdf.invoices._totals')
</body></html>
