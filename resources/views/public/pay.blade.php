@extends('public.layout')
@section('title', 'Bill '.$voucher->voucher_number)
@section('content')
<div class="wrap doc" style="max-width:520px">
    <p style="margin:0;color:#6b7280;font-size:14px">Bill from</p>
    <h1 style="margin:0 0 20px;font-size:26px">{{ $company->name }}</h1>
    <div class="card">
        <dl style="display:grid;grid-template-columns:max-content 1fr;gap:6px 18px;margin:0;font-size:15px">
            <dt style="color:#6b7280">Bill no.</dt><dd style="margin:0;font-weight:600">{{ $voucher->voucher_number }}</dd>
            <dt style="color:#6b7280">Bill date</dt><dd style="margin:0">{{ $voucher->date->format('d-m-Y') }}</dd>
            <dt style="color:#6b7280">Customer</dt><dd style="margin:0">{{ $voucher->billing_name ?: $voucher->party?->name }}</dd>
            <dt style="color:#6b7280">Bill amount</dt><dd style="margin:0">₹ {{ \App\Support\Money::format($voucher->grand_total) }}</dd>
            @if ($due)<dt style="color:#6b7280">Due date</dt><dd style="margin:0">{{ $due->format('d-m-Y') }}</dd>@endif
            <dt style="color:#6b7280">Amount due</dt><dd style="margin:0;font-weight:700;font-size:18px">₹ {{ \App\Support\Money::format($pending) }}</dd>
        </dl>
    </div>
    @if (! $pending->isPositive())
        <p style="margin-top:20px;font-weight:600;color:#15803d">Nothing is due on this bill. Thank you!</p>
    @elseif ($upi)
        <p style="margin:24px 0 10px"><a class="btn" href="{{ $upi }}">Pay ₹ {{ \App\Support\Money::format($pending) }} with a UPI app</a></p>
        <p style="margin:0;color:#6b7280;font-size:14px">On a computer, scan this code with any UPI app:</p>
        <img src="{{ $qr }}" alt="UPI payment QR code for ₹ {{ \App\Support\Money::format($pending) }}" width="200" height="200" style="margin-top:8px">
    @else
        <p style="margin-top:20px;color:#4b5563">Please pay {{ $company->name }} the way you usually do.</p>
    @endif
    <p style="margin-top:24px"><a class="btn alt" href="{{ $pdfUrl }}">Open the bill (PDF)</a></p>
    <p style="margin-top:24px;color:#6b7280;font-size:13px">Payments are made to {{ $company->name }} directly. If you have already paid, please ignore this page.</p>
</div>
@endsection
