<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · Aristo: Billing &amp; GST</title>
    <style>
        body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f4f6fa;margin:0;color:#1f2937}
        .card{max-width:420px;margin:10vh auto;background:#fff;border-radius:12px;padding:32px;box-shadow:0 2px 12px rgba(0,0,0,.08)}
        h1{font-size:22px;margin:0 0 12px}
        label{display:block;font-size:14px;margin:14px 0 4px}
        input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #cbd5e1;border-radius:8px;font-size:15px}
        button{margin-top:20px;width:100%;padding:11px;border:0;border-radius:8px;background:#1d4ed8;color:#fff;font-size:15px;cursor:pointer}
        .error{color:#b91c1c;font-size:14px;margin-top:8px}
        .brand{font-weight:600;color:#1d4ed8;margin-bottom:18px}
    </style>
</head>
<body>
<div class="card">
    <div class="brand">Aristo: Billing &amp; GST</div>
    @yield('content')
</div>
</body>
</html>
