@php
    $impersonatorId = session(\App\Http\Controllers\Web\ImpersonationController::SESSION_KEY);
    $impersonator = $impersonatorId ? \App\Models\User::query()->find($impersonatorId) : null;
    $impersonating = $impersonator !== null;
    $current = auth()->user()?->account;
    $accounts = $impersonating
        ? \App\Models\Account::query()->managedBy($impersonator)->where('status', \App\Models\Account::STATUS_ACTIVE)->whereNull('deletion_requested_at')->orderBy('name')->limit(1000)->get(['id', 'name', 'email'])
        : collect();
@endphp
@if ($impersonating)
    <div id="impersonation-banner" style="position:sticky;top:0;z-index:50;display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;padding:.5rem 1rem;background:#EA8B0F;color:#fff;font-size:.875rem;font-weight:500;">
        <span>Viewing as <strong>{{ $current?->name ?? auth()->user()?->name }}</strong> (admin impersonation)</span>
        <form method="POST" action="{{ route('impersonation.switch') }}" style="display:flex;align-items:center;gap:.5rem;margin:0;">
            @csrf
            <label for="impersonation-switch" style="opacity:.9;">Switch subscriber</label>
            <select id="impersonation-switch" name="account_id" onchange="this.form.submit()" style="color:#111;border-radius:.375rem;padding:.25rem 2rem .25rem .5rem;font-size:.8125rem;max-width:22rem;">
                @foreach ($accounts as $a)
                    <option value="{{ $a->id }}" @selected($current?->id === $a->id)>{{ $a->name }} · {{ $a->email }}</option>
                @endforeach
            </select>
        </form>
        @if (session('impersonation_error'))
            <span style="background:#7f1d1d;padding:.125rem .5rem;border-radius:.25rem;">{{ session('impersonation_error') }}</span>
        @endif
        <form method="POST" action="{{ route('impersonation.stop') }}" style="margin:0 0 0 auto;">
            @csrf
            <button type="submit" style="background:#0B1460;color:#fff;border-radius:.375rem;padding:.3rem .8rem;font-weight:600;">Stop impersonating</button>
        </form>
    </div>
@endif
