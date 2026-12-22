<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'GST billing and accounting') · Aristo: Billing &amp; GST</title>
    <meta name="description" content="Aristo: Billing & GST. GST invoices, purchases, receipts, payments and double-entry accounting with reports, on web and mobile.">
    <style>
        *{box-sizing:border-box}
        body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;margin:0;color:#1f2937;background:#fff;line-height:1.6}
        a{color:#1d4ed8}
        header{border-bottom:1px solid #e5e7eb}
        .wrap{max-width:980px;margin:0 auto;padding:0 20px}
        nav{display:flex;align-items:center;justify-content:space-between;height:64px}
        .brand{font-weight:700;color:#1d4ed8;text-decoration:none;font-size:18px}
        .btn{display:inline-block;padding:10px 18px;border-radius:8px;background:#1d4ed8;color:#fff;text-decoration:none;font-weight:600}
        .btn.alt{background:#fff;color:#1d4ed8;border:1px solid #1d4ed8}
        nav .links a{margin-left:16px;text-decoration:none}
        .hero{padding:64px 0 40px;text-align:center}
        .hero h1{font-size:38px;line-height:1.2;margin:0 0 16px}
        .hero p{font-size:18px;color:#4b5563;max-width:640px;margin:0 auto 28px}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:20px;padding:20px 0 56px}
        .card{border:1px solid #e5e7eb;border-radius:12px;padding:20px}
        .card h3{margin:0 0 8px;font-size:17px}
        .card p{margin:0;color:#4b5563;font-size:15px}
        .doc{padding:40px 0 60px;max-width:760px}
        .doc h1{font-size:30px}
        .doc h2{font-size:20px;margin-top:28px}
        footer{border-top:1px solid #e5e7eb;padding:24px 0;color:#6b7280;font-size:14px}
        footer a{margin-right:16px}
        form label{display:block;margin:14px 0 4px;font-size:14px}
        form input[type=email],form input[type=password]{width:100%;max-width:420px;padding:10px;border:1px solid #cbd5e1;border-radius:8px;font-size:15px}
        .error{color:#b91c1c}
        button{margin-top:20px;padding:11px 20px;border:0;border-radius:8px;background:#b91c1c;color:#fff;font-size:15px;cursor:pointer}
    </style>
</head>
<body>
<header><div class="wrap"><nav>
    <a class="brand" href="{{ url('/') }}">Aristo: Billing &amp; GST</a>
    <div class="links"><a href="{{ url('/app/login') }}">Log in</a> <a class="btn" href="{{ url('/app/register') }}">Start free</a></div>
</nav></div></header>
@yield('content')
<footer><div class="wrap">
    <a href="{{ route('public.privacy') }}">Privacy policy</a>
    <a href="{{ route('public.terms') }}">Terms</a>
    <a href="{{ route('public.delete-account') }}">Delete account</a>
    <a href="mailto:{{ config('billing.support_email') }}">Support</a>
    <div style="margin-top:8px">© {{ date('Y') }} {{ config('billing.operator') }}</div>
</div></footer>
</body>
</html>
