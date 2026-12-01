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
            margin: 0; min-height: 100vh; padding: 24px 16px; background: var(--bg); color: var(--text);
            font-family: 'Poppins', system-ui, -apple-system, 'Segoe UI', sans-serif; font-weight: 400; line-height: 1.5;
        }
        .page { max-width: 880px; margin: 0 auto; }
        header.top { display: flex; align-items: center; gap: 12px; margin-bottom: 24px; }
        header.top img { width: 40px; height: 40px; border-radius: 10px; }
        header.top .product { font-size: .8rem; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); }
        h1 { font-size: 1.5rem; font-weight: 700; letter-spacing: -.02em; margin: 0; }
        h2 { font-size: 1.05rem; font-weight: 600; margin: 0 0 12px; display: flex; align-items: center; gap: 10px; }
        .panel { background: var(--panel); border: 1px solid var(--panel-border); border-radius: 16px; padding: 20px; margin-bottom: 20px; box-shadow: var(--shadow); }
        .dot { width: 12px; height: 12px; border-radius: 50%; display: inline-block; flex: none; }
        .row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; padding: 12px 0; border-top: 1px solid var(--panel-border); }
        .row:first-of-type { border-top: 0; }
        .who { flex: 1 1 220px; min-width: 0; }
        .who .name { font-weight: 600; }
        .who .email { color: var(--muted); font-size: .85rem; word-break: break-all; }
        .badge { font-size: .75rem; padding: 2px 10px; border-radius: 999px; border: 1px solid var(--panel-border); color: var(--muted); }
        .badge.on { color: var(--ok); border-color: var(--ok); }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .actions form { margin: 0; }
        input[type=email], input[type=text], select, input[readonly] {
            padding: 10px 12px; font: inherit; font-size: .9rem; color: var(--text); background: var(--input-bg);
            border: 1px solid var(--input-border); border-radius: 10px; min-width: 0;
        }
        input:focus-visible, select:focus-visible, button:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .btn {
            padding: 9px 14px; font: inherit; font-size: .85rem; font-weight: 600; cursor: pointer;
            color: var(--accent-text); background: var(--accent); border: 0; border-radius: 10px;
        }
        .btn.ghost { background: transparent; color: var(--text); border: 1px solid var(--input-border); }
        .btn.danger { background: transparent; color: var(--error); border: 1px solid var(--error); }
        .btn:hover { filter: brightness(1.06); }
        .invite { display: flex; flex-wrap: wrap; gap: 10px; }
        .invite input[type=email] { flex: 1 1 240px; }
        .copy { display: flex; gap: 8px; margin-top: 8px; }
        .copy input { flex: 1; }
        .flash { border-left: 4px solid var(--accent); }
        .flash.err { border-left-color: var(--error); color: var(--error); }
        .error { color: var(--error); font-size: .85rem; margin: 6px 0 0; }
        nav.settings { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 18px; margin: -8px 0 24px; font-size: .85rem; }
        nav.settings a, nav.settings button { color: var(--muted); text-decoration: none; font: inherit; background: none; border: 0; padding: 0; cursor: pointer; }
        nav.settings a:hover, nav.settings button:hover, nav.settings a[aria-current=page] { color: var(--text); }
        nav.settings form { margin: 0; }
        .hint { font-size: .8rem; color: var(--muted); margin: 0; }
        .stack { display: grid; gap: 14px; }
        .stack label { font-size: .85rem; font-weight: 600; }
        .stack label input[type=text], .stack label select { width: 100%; max-width: 420px; margin-top: 6px; }
        .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 20px; }
        .card { background: var(--panel); border: 1px solid var(--panel-border); border-radius: 14px; padding: 14px 16px; }
        .card .big { font-size: 1.5rem; font-weight: 700; letter-spacing: -.02em; }
        .card .label { font-size: .8rem; color: var(--muted); }
        table.list { width: 100%; border-collapse: collapse; font-size: .88rem; }
        table.list th { text-align: left; font-weight: 600; color: var(--muted); font-size: .78rem; padding: 6px 8px; border-bottom: 1px solid var(--panel-border); }
        table.list td { padding: 9px 8px; border-bottom: 1px solid var(--panel-border); vertical-align: top; }
        table.list a { color: var(--text); font-weight: 600; }
        .table-wrap { overflow-x: auto; }
    </style>
</head>
<body>
    <main class="page">
        <header class="top">
            <img src="/favicon.svg" alt="" width="40" height="40">
            <div>
                <div class="product">{{ config('app.name') }}</div>
                <h1>@yield('heading')</h1>
            </div>
        </header>
        @if (auth()->check() && auth()->user()->two_factor_confirmed_at !== null)
            <nav class="settings" aria-label="Account">
                <a href="{{ route('office') }}" @if (request()->routeIs('office')) aria-current="page" @endif>Office</a>
                <a href="{{ route('history') }}" @if (request()->routeIs('history')) aria-current="page" @endif>History</a>
                @if (\App\Support\TokenHistory::leaderboardEnabled())
                    <a href="{{ route('leaderboard') }}" @if (request()->routeIs('leaderboard')) aria-current="page" @endif>Leaderboard</a>
                @endif
                <a href="{{ route('settings.macs') }}" @if (request()->routeIs('settings.macs')) aria-current="page" @endif>My Macs</a>
                <a href="{{ route('settings.profile') }}" @if (request()->routeIs('settings.profile')) aria-current="page" @endif>My profile</a>
                <a href="{{ route('settings.avatar') }}" @if (request()->routeIs('settings.avatar')) aria-current="page" @endif>My avatar</a>
                @if (auth()->user()->is_admin)
                    <a href="{{ route('admin.people') }}" @if (request()->routeIs('admin.people')) aria-current="page" @endif>People</a>
                    <a href="{{ route('admin.music') }}" @if (request()->routeIs('admin.music*')) aria-current="page" @endif>Office music</a>
                    <a href="{{ route('admin.office') }}" @if (request()->routeIs('admin.office')) aria-current="page" @endif>Office settings</a>
                @endif
                <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Log out</button></form>
            </nav>
        @endif
        @yield('content')
    </main>
</body>
</html>
