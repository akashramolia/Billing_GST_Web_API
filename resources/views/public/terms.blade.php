@extends('public.layout')
@section('title', 'Terms of use')
@section('content')
<div class="wrap doc">
    <h1>Terms of use</h1>
    <p>Last updated: 15 December 2026</p>
    <p>By creating an account on Aristo: Billing &amp; GST you agree to these terms.</p>
    <h2>The service</h2>
    <p>We provide software to create GST invoices and keep accounts. It is currently offered on a free plan. We may introduce paid plans later; we will tell you before any charge applies.</p>
    <h2>Your responsibilities</h2>
    <ul>
        <li>Keep your password safe and the information you enter accurate.</li>
        <li>You are responsible for your GST filings and tax compliance. Check figures with your accountant; the software is a tool and not tax advice.</li>
        <li>Do not misuse the service, try to access other users' data, or use it for unlawful purposes.</li>
    </ul>
    <h2>Your data</h2>
    <p>Your business data belongs to you. See the <a href="{{ route('public.privacy') }}">privacy policy</a> for how we handle it.</p>
    <h2>Availability</h2>
    <p>We work to keep the service available and backed up, but it is provided "as is" without warranties. To the extent the law allows, we are not liable for indirect losses.</p>
    <h2>Suspension and closing</h2>
    <p>We may suspend accounts that break these terms. You can delete your account at any time.</p>
    <h2>Contact</h2>
    <p>Email <a href="mailto:{{ config('billing.support_email') }}">{{ config('billing.support_email') }}</a>.</p>
</div>
@endsection
