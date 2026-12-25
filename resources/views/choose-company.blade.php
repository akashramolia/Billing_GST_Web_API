<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose a company · Aristo: Billing &amp; GST</title>
    <style>
        body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;margin:0;background:#f6f7fb;color:#1f2937;line-height:1.5}
        header{background:#1b27c1;color:#fff;padding:16px 24px;display:flex;justify-content:space-between;align-items:center;gap:16px}
        header strong{font-size:18px}
        header button{font:inherit;background:none;border:1px solid rgba(255,255,255,.6);border-radius:8px;color:#fff;padding:6px 14px;cursor:pointer}
        main{max-width:680px;margin:0 auto;padding:32px 20px}
        h1{font-size:26px;margin:0 0 4px}
        main>p{margin:0 0 24px;color:#4b5563}
        h2{font-size:14px;margin:24px 0 8px;color:#4b5563;font-weight:600}
        ul{list-style:none;margin:0;padding:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden}
        li+li{border-top:1px solid #e5e7eb}
        li a{display:flex;align-items:center;gap:14px;padding:14px 18px;color:inherit;text-decoration:none}
        li a:hover,li a:focus-visible{background:#eef0fd;outline:none}
        li span{flex:1;min-width:0;overflow-wrap:anywhere}
        li b{display:block;font-weight:600}
        li small{color:#4b5563}
        li i{font-style:normal;color:#1b27c1;font-size:20px}
    </style>
</head>
<body>
{!! view('filament.impersonation-banner')->render() !!}
<header>
    <strong>Aristo: Billing &amp; GST</strong>
    <form method="post" action="{{ url('app/logout') }}">@csrf<button type="submit">Log out</button></form>
</header>
<main>
    <h1>Choose a company</h1>
    <p>Hello {{ $user->name }}. You can change the company at any time from the menu.</p>
    @foreach ($groups as $companies)
        <h2>{{ $companies->first()->account?->name }}</h2>
        <ul>
            @foreach ($companies as $company)
                <li><a href="{{ $url($company) }}">
                    <span><b>{{ $company->name }}</b><small>{{ $company->gstin ?? $company->state?->name }}</small></span><i aria-hidden="true">&rsaquo;</i>
                </a></li>
            @endforeach
        </ul>
    @endforeach
</main>
</body>
</html>
