<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ config('app.name') }} · 2D</title>
@php($ws = auth()->user()->workspace)
<meta name="office-workspace" content="{{ $ws->name }}" data-product="{{ config('app.name') }}">
<link rel="icon" type="image/svg+xml" href="/favicon.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<script>try { const th = new URLSearchParams(location.search).get("theme"); if (th === "dark" || th === "light") document.documentElement.dataset.theme = th; } catch {}</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap">
<style>
  :root {
    --bg: #f3f4f6; --card: #ffffff; --ink: #0a1c26; --muted: #6b7280; --line: #dfe3e8;
    --red: #c83a33; --red-bg: #fdecea; --amber: #a86500; --amber-bg: #fdf1dc;
    --green: #1f7a4d; --green-bg: #e3f3ea; --grey-bg: #e9ecef;
    --teal-a: #19a09b; --teal-b: #19a09b;
  }
  @media (prefers-color-scheme: dark) {
    :root:not([data-theme="light"]) {
      --bg: #0a1c26; --card: #0f2631; --ink: #f1f5f7; --muted: #9ca3af; --line: #1d3b4a;
      --red: #ff7b73; --red-bg: #3a1f26; --amber: #f2c063; --amber-bg: #3a3118;
      --green: #62d9a3; --green-bg: #12342f; --grey-bg: #14303d;
      --teal-a: #19a09b; --teal-b: #75e6e2;
    }
  }
  :root[data-theme="dark"] {
    --bg: #0a1c26; --card: #0f2631; --ink: #f1f5f7; --muted: #9ca3af; --line: #1d3b4a;
    --red: #ff7b73; --red-bg: #3a1f26; --amber: #f2c063; --amber-bg: #3a3118;
    --green: #62d9a3; --green-bg: #12342f; --grey-bg: #14303d;
    --teal-a: #19a09b; --teal-b: #75e6e2;
  }
  * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--ink);          font: 15px/1.45 "Poppins", -apple-system, BlinkMacSystemFont, system-ui, sans-serif; }
  header { position: sticky; top: 0; z-index: 5; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
           padding: 12px 16px; background: color-mix(in srgb, var(--bg) 82%, transparent); backdrop-filter: blur(8px);
           border-bottom: 1px solid var(--line); }
  h1 { font-size: 20px; margin: 0; letter-spacing: -0.01em; font-weight: 700; display: flex; align-items: center; gap: 8px; }
  h1 img { width: 28px; height: 28px; border-radius: 7px; }
  h1 .brand { background: linear-gradient(90deg, var(--teal-a), var(--teal-b)); -webkit-background-clip: text; background-clip: text; color: transparent; }
  .counts { display: flex; gap: 6px; flex-wrap: wrap; }
  .count { font-size: 11.5px; font-weight: 600; padding: 1px 9px; border-radius: 999px; }
  .count.needs { background: var(--red-bg); color: var(--red); }
  .count.busy { background: var(--green-bg); color: var(--green); }
  .count.done { background: var(--grey-bg); color: var(--muted); }
  .meta { color: var(--muted); font-size: 13px; margin-right: auto; }
  nav { display: flex; align-items: center; gap: 6px 14px; flex-wrap: wrap; font-size: 13px; }
  nav a, nav form button { color: var(--muted); text-decoration: none; background: none; border: 0; padding: 0; font: inherit; cursor: pointer; }
  nav a:hover, nav form button:hover { color: var(--ink); }
  nav form { margin: 0; }
  button, .btn { font: inherit; font-size: 13px; padding: 6px 12px; border-radius: 8px; cursor: pointer; text-decoration: none;
                 border: 1px solid var(--line); background: var(--card); color: var(--ink); }
  button:hover, .btn:hover { border-color: var(--teal-a); }
  button:focus-visible, a:focus-visible { outline: 2px solid var(--teal-a); outline-offset: 2px; }
  .cico { width: 16px; height: 16px; border-radius: 4px; vertical-align: -3px; margin-right: 6px; }
  .chip { display: inline-block; font-size: 11px; font-weight: 650; padding: 0 8px; border-radius: 999px; }
  .blocked .chip { background: var(--red-bg); color: var(--red); }
  .idle .chip { background: var(--amber-bg); color: var(--amber); }
  .busy .chip { background: var(--green-bg); color: var(--green); }
  .done .chip, .stopped .chip, .unknown .chip, .offline .chip { background: var(--grey-bg); color: var(--muted); }
  .error { margin: 12px 16px 0; background: var(--red-bg); color: var(--red); padding: 10px 14px; border-radius: 10px; }
  main { max-width: 1100px; margin: 0 auto; padding: 16px; display: grid; gap: 18px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 14px 16px; }
  .card h2, .company h2 { font-size: 15px; margin: 0 0 8px; font-weight: 700; }
  #done { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 2px 18px; }
  #done li { display: flex; gap: 8px; align-items: baseline; padding: 5px 0; border-bottom: 1px solid var(--line); font-size: 13px; }
  #done .who { font-weight: 600; word-break: break-word; }
  #done .proj { color: var(--muted); }
  #done .dur { margin-left: auto; color: var(--green); font-weight: 600; white-space: nowrap; }
  .muted { color: var(--muted); font-size: 13px; }
  .company { border-top: 3px solid var(--accent); padding-top: 10px; }
  .people { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 12px; }
  .person { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 12px 14px; }
  .person.away { opacity: .8; }
  .p-head { display: flex; align-items: center; gap: 6px 8px; flex-wrap: wrap; margin-bottom: 8px; }
  .p-name { font-weight: 700; }
  .you { font-size: 10px; font-weight: 700; padding: 0 6px; border-radius: 999px; background: var(--teal-a); color: #0a1c26; }
  .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--muted); }
  .dot.on { background: var(--green); }
  .p-state { font-size: 12px; color: var(--muted); }
  .p-count { margin-left: auto; font-size: 12px; color: var(--muted); }
  .agents { display: grid; gap: 6px; }
  .agent { display: block; width: 100%; text-align: left; font: inherit; color: inherit; background: var(--bg); border: 1px solid var(--line);
           border-left: 4px solid var(--muted); border-radius: 10px; padding: 7px 10px; }
  .agent.needs { border-left-color: var(--red); }
  .agent.busy { border-left-color: var(--green); }
  .agent.parked, .agent.offline { opacity: .8; }
  .agent.mine { cursor: pointer; }
  .agent.mine:hover { border-color: var(--teal-a); }
  .agent.stuck .chip { box-shadow: 0 0 0 2px var(--red); background: var(--red-bg); color: var(--red); }
  .needs .chip { background: var(--red-bg); color: var(--red); }
  .parked .chip { background: var(--amber-bg); color: var(--amber); }
  .a-top { display: flex; align-items: center; gap: 4px 8px; flex-wrap: wrap; }
  .a-name { font-weight: 650; font-size: 14px; word-break: break-word; }
  .warn { font-size: 12px; font-weight: 700; color: var(--red); }
  .a-meta { display: flex; gap: 2px 12px; flex-wrap: wrap; color: var(--muted); font-size: 12px; margin-top: 2px; word-break: break-word; }
  .none { color: var(--muted); font-size: 13px; }
  .hint { color: var(--muted); font-size: 12px; text-align: center; padding-bottom: 20px; }
  @media (max-width: 640px) { h1 { font-size: 17px; } main { padding: 12px; } .people { grid-template-columns: 1fr; } #done { grid-template-columns: 1fr; } }
</style>
@include('partials.agent-panel-css')
@include('partials.usage-css')
<style>
  .p-usage { font-size: 12px; color: var(--muted); margin: -4px 0 8px; }
  .p-usage[hidden] { display: none; }
  .card.jam { display: flex; flex-direction: column; gap: 12px; }
  .card.jam[hidden], .card.jam [hidden] { display: none; }
  .card.jam .j-row { display: flex; align-items: center; gap: 10px 14px; flex-wrap: wrap; }
  .card.jam .j-np { display: flex; align-items: center; gap: 12px; }
  .card.jam .j-row + .j-np { border-top: 1px solid var(--line); padding-top: 12px; }
  .card.jam .np-art { width: 56px; height: 56px; border-radius: 6px; padding: 0; background: var(--line); flex: none; object-fit: cover; }
  .card.jam .np-text { min-width: 0; flex: 1; }
  .card.jam .np-state { font-size: 11px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--teal-a); }
  .card.jam .np-title { font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .card.jam .np-artists { color: var(--muted); font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .card.jam .np-bar { height: 5px; border-radius: 3px; background: var(--line); margin: 6px 0 3px; overflow: hidden; max-width: 420px; }
  .card.jam .np-bar span { display: block; height: 100%; width: 0; background: var(--teal-a); }
  .card.jam .np-foot { display: flex; gap: 14px; font-size: 12px; color: var(--muted); }
  .card.jam .np-open { color: var(--teal-a); font-weight: 600; }
  .card.jam .j-title { font-weight: 700; }
  .card.jam .j-label { color: var(--muted); }
  .card.jam .btn { margin-left: auto; background: linear-gradient(90deg, var(--teal-a), var(--teal-b)); color: #0a1c26; border-color: transparent; font-weight: 600; }
  .card.jam .j-row img { width: 64px; height: 64px; border-radius: 8px; background: #fff; padding: 3px; }
  .card.gauge { font-size: 14px; gap: 6px 22px; }
  .card.gauge .g-bar { width: 110px; height: 9px; }
  .card.lb { display: block; color: inherit; text-decoration: none; }
  .card.lb[hidden] { display: none; }
  .card.lb:hover { border-color: var(--teal-a); }
  .card.lb .lb-title::after { content: " ›"; color: var(--muted); }
  .card.lb ol { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 4px 18px; }
  .card.lb li { display: flex; gap: 8px; align-items: baseline; font-size: 13px; padding: 4px 0; border-bottom: 1px solid var(--line); }
  .card.lb .lb-rank { color: var(--teal-a); font-weight: 700; width: 1.2em; }
  .card.lb .lb-name { font-weight: 600; word-break: break-word; }
  .card.lb .lb-tok { margin-left: auto; font-weight: 600; white-space: nowrap; }
  .card.lb .lb-pct { color: var(--muted); width: 3.2em; text-align: right; white-space: nowrap; }
</style>
@include('partials.office-importmap')
</head>
<body>
<header>
  <h1><img src="/favicon.svg" alt="" width="28" height="28"><span class="brand">{{ config('app.name') }}</span></h1>
  <div class="counts" id="counts"></div>
  <span class="meta" id="meta" aria-live="polite">Loading…</span>
  <button type="button" id="mute" aria-pressed="false" title="Sound cues for your own agents">🔊 Sound on</button>
  <button type="button" id="notify">🔔 Turn on notifications</button>
  <nav aria-label="Account">
    <a href="{{ route('office') }}" id="view-switch">3D view</a>
    <a href="{{ route('settings.macs') }}">My Macs</a>
    <a href="{{ route('settings.avatar') }}">My avatar</a>
    @if (auth()->user()->is_admin)
      <a href="{{ route('admin.people') }}">Admin</a>
    @endif
    <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Log out</button></form>
  </nav>
</header>
<div id="error" class="error" hidden></div>
<main>
  <section class="card jam" id="jam" aria-label="Office music" hidden><div class="j-row" id="jam-row" hidden></div><div class="j-np" id="jam-np" hidden></div></section>
  <section class="card gauge" id="gauge" aria-label="Claude usage" hidden></section>
  <a class="card lb" id="leaderboard" href="{{ route('leaderboard') }}" aria-label="Weekly token leaderboard" hidden><h2 class="lb-title"></h2><ol class="lb-rows"></ol></a>
  <section class="card" aria-labelledby="done-title">
    <h2 id="done-title">Done today ✓</h2>
    <p class="muted" id="done-empty">Nothing finished yet today.</p>
    <ul id="done"></ul>
  </section>
  <div id="groups"></div>
  <div class="hint">Click one of your agents for details · N: next agent waiting on you</div>
</main>

@include('partials.agent-panel')

<script type="module" src="/js/office/office-2d.js?v={{ config('office.revision') }}"></script>
</body>
</html>
