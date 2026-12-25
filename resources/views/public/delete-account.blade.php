@extends('public.layout')
@section('title', 'Delete account')
@section('content')
<div class="wrap doc">
    <h1>Delete your account</h1>
    <p>This deletes your Aristo: Billing &amp; GST account together with all its companies, masters, vouchers, invoices and uploaded files. Deletion happens 30 days after the request; until then you can cancel by emailing <a href="mailto:{{ config('billing.support_email') }}">{{ config('billing.support_email') }}</a>. You are signed out of all devices straight away.</p>
    <p>You can also delete your account in the mobile app (Profile → Delete account) or in the web app profile.</p>
    @if (! empty($failed))<p class="error">The email or password is not correct.</p>@endif
    @if (! empty($refused))<p class="error">{{ $refused }}</p>@endif
    @if ($errors->any())<p class="error">{{ $errors->first() }}</p>@endif
    <form method="post" action="{{ route('public.delete-account.submit') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" type="email" name="email" value="{{ $email ?? old('email') }}" required autocomplete="email">
        <label for="password">Password</label>
        <input id="password" type="password" name="password" required autocomplete="current-password">
        <label><input type="checkbox" name="confirm" value="1" required> I understand all my data will be permanently deleted.</label>
        <button type="submit">Request deletion</button>
    </form>
</div>
@endsection
