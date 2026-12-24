@extends('public.layout')
@section('title', 'Privacy policy')
@section('content')
<div class="wrap doc">
    <h1>Privacy policy</h1>
    <p>Last updated: 15 December 2026</p>
    <p>This policy explains how {{ config('billing.operator') }} ("we") handles data in Aristo: Billing &amp; GST (the website at {{ url('/') }} and the mobile apps).</p>
    <h2>What we collect</h2>
    <ul>
        <li><strong>Account data:</strong> your name, business name, email address, mobile number and a hashed password.</li>
        <li><strong>Business data you enter:</strong> companies, GSTINs, addresses, clients, suppliers, products, vouchers, invoices and logos.</li>
        <li><strong>Technical data:</strong> IP address, device name for app sign-ins, and server logs needed for security.</li>
    </ul>
    <p>The data of your customers and suppliers that you enter is processed on your behalf. They do not get accounts.</p>
    <h2>How we use it</h2>
    <p>To provide the service: sign-in, keeping your books, generating PDFs and reports, sending account emails (verification and password reset), backups and security. We do not sell your data or use it for advertising.</p>
    <h2>Sharing</h2>
    <p>We share data only with our hosting provider (servers in which the data is stored) and our email provider for account emails. When you press "Fetch details" on a GST number, only that number is sent to a GST lookup service to get the public registration details. Invoice links you create are shared only with the people you send them to and expire after 7 days.</p>
    <h2>Storage and security</h2>
    <p>Data is stored in our database over encrypted (HTTPS) connections, each business's data is kept separate, passwords are hashed, and daily encrypted backups are kept for up to 3 months.</p>
    <h2>Your choices</h2>
    <p>You can edit your data at any time, export reports, and delete your account from the app, from your profile, or on the <a href="{{ route('public.delete-account') }}">delete account</a> page. Deletion removes your account, companies and all their data 30 days after the request; backups containing it expire within 3 months.</p>
    <h2>Contact</h2>
    <p>Email <a href="mailto:{{ config('billing.support_email') }}">{{ config('billing.support_email') }}</a>.</p>
</div>
@endsection
