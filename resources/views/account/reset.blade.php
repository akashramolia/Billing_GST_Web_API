@extends('account.layout')
@section('title', 'Reset password')
@section('content')
    <h1>Set a new password</h1>
    <form method="post" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required autocomplete="email">
        <label for="password">New password</label>
        <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password">
        <label for="password_confirmation">Confirm new password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required minlength="8" autocomplete="new-password">
        @if (! empty($error))<div class="error">{{ $error }}</div>@endif
        @foreach ($errors->all() as $e)<div class="error">{{ $e }}</div>@endforeach
        <button type="submit">Change password</button>
    </form>
@endsection
