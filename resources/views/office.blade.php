<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ config('app.name') }}</title>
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
    --bg: #f3f4f6; --card: #ffffff; --ink: #0a1c26; --muted: #5b6370; --line: #dfe3e8;
    --red: #b42f29; --red-bg: #fdecea; --amber: #8f5600; --amber-bg: #fdf1dc;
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
  html, body { height: 100%; }
  body { margin: 0; background: var(--bg); color: var(--ink); overflow: hidden;
         font: 15px/1.45 "Poppins", -apple-system, BlinkMacSystemFont, system-ui, sans-serif; }
  header { position: fixed; inset: 0 0 auto 0; z-index: 5; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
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
  #stage { position: fixed; inset: 0; }
  #stage canvas { display: block; }
  .labels { position: absolute; inset: 0; pointer-events: none; }
  .error { position: fixed; z-index: 6; left: 16px; right: 16px; top: 70px; background: var(--red-bg); color: var(--red); padding: 10px 14px; border-radius: 10px; }
  .hint { position: fixed; z-index: 4; left: 16px; bottom: 14px; color: var(--muted); font-size: 12px;
          background: color-mix(in srgb, var(--bg) 80%, transparent); padding: 4px 10px; border-radius: 8px; }
  .nogl { position: fixed; inset: 0; display: grid; place-items: center; text-align: center; padding: 16px; }

  /* name tags */
  .tag { pointer-events: auto; cursor: pointer; text-align: center; background: var(--card); border: 1px solid var(--line); position: relative;
         border-radius: 8px; padding: 3px 7px 4px 10px; max-width: 160px; box-shadow: 0 2px 6px rgba(0,0,0,.12); margin-top: 6px; overflow: hidden; }
  .tag .stripe, .podsign .stripe { position: absolute; left: 0; top: 0; bottom: 0; width: 4px; }
  .tag .chip { white-space: nowrap; }
  .tag .badge { display: none; }
  .tag.mini:not(.hover) { padding: 1px 7px 1px 10px; }
  .tag.mini:not(.hover) .n, .tag.mini:not(.hover) .chip { display: none; }
  .tag.mini:not(.hover) .badge { display: inline; font-size: 11px; font-weight: 600; }
  .tag:hover { border-color: var(--muted); }
  .tag.compact { max-width: 108px; padding: 1px 6px 1px 9px; margin-top: 0; box-shadow: 0 1px 3px rgba(0,0,0,.12); }
  .tag.compact .n { font-size: 10.5px; }
  .tag.compact:not(.hover):not(:hover) .chip, .tag.compact:not(.hover):not(:hover) .n .full { display: none; }
  .tag:not(.compact) .n .short, .tag.compact.hover .n .short, .tag.compact:hover .n .short { display: none; }
  .tag.compact.hover, .tag.compact:hover { max-width: 170px; }
  .tag.mine { border-color: var(--teal-a); }
  .tag .n { font-weight: 650; font-size: 11.5px; line-height: 1.2; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .cico { width: 13px; height: 13px; border-radius: 3px; vertical-align: -2px; margin-right: 4px; }
  .tag.senior { cursor: default; max-width: 190px; }
  .tag.senior.away { border-style: dashed; }
  .tag .you { display: inline-block; font-size: 9.5px; font-weight: 700; padding: 0 5px; margin-left: 2px; border-radius: 999px; background: var(--teal-a); color: #0a1c26; vertical-align: 1px; }
  .tag .more { display: inline-block; margin-left: 4px; font-size: 10.5px; font-weight: 700; color: var(--red); }
  .chip { display: inline-block; font-size: 10.5px; font-weight: 650; padding: 0 7px; border-radius: 999px; margin-top: 2px; }
  .blocked .chip { background: var(--red-bg); color: var(--red); }
  .idle .chip { background: var(--amber-bg); color: var(--amber); }
  .busy .chip { background: var(--green-bg); color: var(--green); }
  .done .chip, .stopped .chip, .unknown .chip, .offline .chip, .senior .chip { background: var(--grey-bg); color: var(--muted); }
  .senior.needs .chip { background: var(--red-bg); color: var(--red); }
  .tag.stuck .chip { box-shadow: 0 0 0 2px var(--red); background: var(--red-bg); color: var(--red); }
  .tag.traytag, .tag.clocktag { cursor: default; pointer-events: none; font-size: 11.5px; font-weight: 650; padding: 2px 8px; white-space: nowrap; max-width: none; }

  /* whiteboard list */
  #board-dlg { width: min(640px, calc(100vw - 32px)); }
  #board-dlg h2 { font-size: 16px; margin: 14px 0 6px; }
  #board-dlg h2:first-child { margin-top: 0; }
  #board-dlg ul { list-style: none; margin: 0; padding: 0; max-height: 42vh; overflow: auto; }
  #board-dlg li { display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline; padding: 6px 0; border-bottom: 1px solid var(--line); font-size: 13px; }
  #board-dlg li .who { font-weight: 650; word-break: break-word; }
  #board-dlg li .proj, #board-dlg li .subs { color: var(--muted); }
  #board-dlg li .state { margin-left: auto; font-weight: 600; white-space: nowrap; }
  #board-dlg li .warn { color: var(--red); font-weight: 700; }
  #board-dlg li .warn:empty, #board-dlg li .subs:empty, #board-dlg li .proj:empty { display: none; }
  #board-dlg li.needs .state { color: var(--red); }
  .roomsign { background: var(--card); color: var(--ink); font-weight: 700; font-size: 13px; padding: 5px 12px;
              border-radius: 8px; border: 1px solid var(--line); box-shadow: 0 2px 0 var(--line); white-space: nowrap; }
  .podsign { position: relative; pointer-events: auto; background: var(--card); color: var(--ink); font-weight: 600; font-size: 11px; padding: 2px 9px 2px 11px;
             border-radius: 6px; border: 1px solid var(--line); white-space: nowrap; overflow: hidden; max-width: 150px; text-overflow: ellipsis; }

</style>
@include('partials.agent-panel-css')
@include('partials.usage-css')
<style>
  .tag .use { font-size: 10px; line-height: 1.25; color: var(--muted); margin-top: 2px; white-space: normal; }
  .tag .use span { white-space: nowrap; }
  @media (max-width: 640px) { .hint { display: none; } h1 { font-size: 17px; } .gauge.compact { display: none; } }
  /* Phones: per-agent and per-person labels overlap into a strip, so they go (tap a figure for details). */
  @media (max-width: 600px) { .labels .tag:not(.traytag):not(.clocktag), .labels .podsign { display: none; } }
  .listview-tip { position: fixed; z-index: 5; left: 16px; right: 16px; bottom: 14px; display: flex; align-items: center; gap: 10px;
                  background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; box-shadow: 0 6px 20px rgba(0,0,0,.15); font-size: 14px; }
  .listview-tip[hidden] { display: none; }
  .listview-tip span { flex: 1; }
  .listview-tip a { color: var(--ink); font-weight: 700; white-space: nowrap; }
  .listview-tip button { border: 0; background: none; font-size: 18px; line-height: 1; padding: 4px 6px; color: var(--muted); }
</style>
@include('partials.office-importmap')
</head>
<body>
<header>
  <h1><img src="/favicon.svg" alt="" width="28" height="28"><span class="brand">{{ config('app.name') }}</span></h1>
  <div class="counts" id="counts"></div>
  <div class="gauge compact" id="gauge" hidden></div>
  <span class="meta" id="meta" aria-live="polite">Loading…</span>
  <button type="button" id="jam-chip" title="Join the office Jam" hidden>🎵 Jam on</button>
  <button type="button" id="mute" aria-pressed="false" title="Sound cues for your own agents">🔊 Sound on</button>
  <button type="button" id="notify">🔔 Turn on notifications</button>
  @include('partials.office-nav', ['switchTo' => 'office.2d'])
</header>
<div id="stage" aria-label="3D office: Leads, Dev floor, Meeting room, Break room"></div>
<div id="error" class="error" hidden></div>
@include('partials.first-run', ['floating' => true])
<div class="listview-tip" id="listview-tip" role="note" hidden>
  <span>This office is easier to read as a list</span>
  <a href="{{ route('office.2d') }}">Switch to 2D</a>
  <button type="button" id="listview-tip-close" aria-label="Dismiss">&times;</button>
</div>
<script>
  (function () {
    var tip = document.getElementById('listview-tip'), key = 'vo.listTipDismissed';
    var small = matchMedia('(max-width: 699px)').matches || matchMedia('(hover: none) and (pointer: coarse)').matches;
    var dismissed = false;
    try { dismissed = localStorage.getItem(key) === '1'; } catch (e) {}
    tip.hidden = !small || dismissed;
    document.getElementById('listview-tip-close').addEventListener('click', function () {
      tip.hidden = true;
      try { localStorage.setItem(key, '1'); } catch (e) {}
    });
  })();
</script>
<div class="hint">Drag to rotate · scroll to zoom · right-drag to pan · hover a dev for their name · click for details · N: next agent waiting on you</div>

@include('partials.agent-panel')
@include('partials.jam-dialog')

<dialog id="board-dlg" aria-labelledby="board-title">
  <h2 id="board-title">What everyone's working on</h2>
  <ul id="board-working"></ul>
  <h2>Done today ✓</h2>
  <ul id="board-done"></ul>
  <div class="dlg-actions"><button type="button" id="board-close">Close</button></div>
</dialog>

<script type="module" src="/js/office/main.js?v={{ config('office.revision') }}"></script>
</body>
</html>
