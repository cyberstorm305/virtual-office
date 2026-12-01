<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>@yield('title') - {{ config('app.name') }}</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
    @include('partials.brand-tokens')
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px 16px; background: var(--bg); color: var(--text);
            font-family: 'Poppins', system-ui, -apple-system, 'Segoe UI', sans-serif; font-weight: 400; line-height: 1.5;
        }
        .card {
            width: 100%; max-width: 420px; background: var(--panel); border: 1px solid var(--panel-border);
            border-radius: 16px; padding: 32px 28px; box-shadow: var(--shadow);
        }
        .brand { text-align: center; margin-bottom: 20px; }
        .brand img { width: 56px; height: 56px; border-radius: 12px; display: block; margin: 0 auto 12px; }
        .brand .product { font-size: .8rem; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); }
        h1 { font-size: 1.5rem; font-weight: 700; letter-spacing: -.02em; margin: 0 0 8px; text-align: center; }
        h1 .hl { color: var(--accent); }
        p { margin: 0 0 14px; }
        .lead { color: var(--muted); font-size: .9rem; text-align: center; margin-bottom: 20px; }
        label { display: block; font-size: .85rem; font-weight: 600; margin-bottom: 14px; }
        input[type=text], input[type=email], input[type=password] {
            display: block; width: 100%; margin-top: 6px; padding: 11px 12px; font: inherit; font-weight: 400;
            color: var(--text); background: var(--input-bg); border: 1px solid var(--input-border); border-radius: 10px;
        }
        input:focus-visible, button:focus-visible, a:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .btn {
            display: block; width: 100%; margin-top: 8px; padding: 12px 16px; font: inherit; font-weight: 600; cursor: pointer;
            color: var(--accent-text); background: var(--accent); border: 0; border-radius: 10px;
        }
        .btn:hover { filter: brightness(1.06); }
        .link { color: var(--accent); font-size: .85rem; text-decoration: none; }
        .link:hover { text-decoration: underline; }
        .center { text-align: center; margin-top: 16px; margin-bottom: 0; }
        .error { color: var(--error); font-size: .85rem; font-weight: 400; margin: 6px 0 0; display: block; }
        .status { color: var(--ok); font-size: .9rem; text-align: center; }
        .qr { display: flex; justify-content: center; margin: 12px 0; }
        .qr svg { max-width: 100%; height: auto; border-radius: 8px; }
        .key, .codes { background: var(--code-bg); border: 1px solid var(--panel-border); border-radius: 10px; padding: 10px 12px;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .85rem; word-break: break-all; }
        .codes { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 12px; list-style: none; margin: 0 0 14px; }
        .hint { font-size: .8rem; color: var(--muted); }
        .spaced { margin-top: 12px; }
        details { margin: 12px 0; }
        summary { cursor: pointer; font-size: .85rem; color: var(--accent); }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">
            @hasSection('showIcon')
                <img src="/favicon.svg" alt="" width="56" height="56">
            @endif
            <div class="product">{{ config('app.name') }}</div>
        </div>
        @yield('content')
    </main>
</body>
</html>
