<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('pdf.invoices._styles')
<style>.band { background:#1f3b63; color:#fff; padding:10px 12px; } .band .h { color:#fff; font-size:17px }</style></head>
<body>
@if($v->isCancelled())<div class="wm">CANCELLED</div>@endif
<table class="band">
    <tr>
        <td style="width:80px">@if($logo)<img src="{{ $logo }}" style="max-width:75px; max-height:60px; background:#fff; padding:3px">@endif</td>
        <td>
            <div class="h">{{ $company->name }}</div>
            {!! nl2br(e($company->address)) !!}@if($company->city), {{ $company->city }}@endif @if($company->pincode) - {{ $company->pincode }}@endif<br>
            {{ $company->state?->name }} ({{ $company->state?->gst_code }}) @if($company->gstin) · GSTIN {{ $company->gstin }}@endif @if($company->mobile) · {{ $company->mobile }}@endif
        </td>
        <td class="num" style="width:150px"><span class="title">{{ $title }}</span><br>{{ $copy }}<br><br># {{ $v->voucher_number }}<br>{{ $v->date->format('d M Y') }}</td>
    </tr>
</table>
<div style="height:6px"></div>
@include('pdf.invoices._parties')
<div style="height:6px"></div>
@include('pdf.invoices._items', ['accent' => '#dfe7f3'])
@include('pdf.invoices._totals')
</body></html>
