<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Not allowed · Aristo: Billing &amp; GST</title>
    <style>
        body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f6f7fb;color:#1f2937;line-height:1.6}
        main{max-width:460px;padding:24px;text-align:center}
        h1{font-size:24px;margin:0 0 8px}
        p{margin:0 0 24px;color:#4b5563}
        a,button{font:inherit;border:0;cursor:pointer;display:inline-block;padding:10px 18px;border-radius:8px;background:#1b27c1;color:#fff;text-decoration:none;font-weight:600}
    </style>
</head>
<body>
<main>
@if ($exception->getMessage() === \App\Models\User::NO_COMPANY)
    <h1>No company to open yet</h1>
    <p>No company is assigned to your login. Ask the owner of the business to choose one for you under Users.</p>
    <form method="post" action="{{ url('/app/logout') }}">@csrf<button type="submit">Log out</button></form>
@else
    <h1>You can't open this page</h1>
    <p>Your login does not have the right to use it. If you need it, ask the owner of the business to change your role.</p>
    <a href="{{ url(request()->is('admin*') ? '/admin' : '/app') }}">Go to the home page</a>
@endif
</main>
</body>
</html>
