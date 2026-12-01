{{--
    The office header's nav (3D and 2D): the view switch, History and Leaderboard stay visible; the account
    links (same order as on every other page) fold into a compact menu so the header keeps to one row.
    $switchTo: 'office' (3D) or 'office.2d'.
--}}
<nav aria-label="Account" class="office-nav">
    <a href="{{ route($switchTo) }}" id="view-switch">{{ $switchTo === 'office' ? '3D view' : '2D view' }}</a>
    <a href="{{ route('history') }}">History</a>
    @if (\App\Support\TokenHistory::leaderboardEnabled())
        <a href="{{ route('leaderboard') }}">Leaderboard</a>
    @endif
    <details class="acct" id="acct">
        <summary>{{ \Illuminate\Support\Str::before(auth()->user()->name, ' ') ?: 'Account' }} <span aria-hidden="true">▾</span><span class="sr-only"> (account menu)</span></summary>
        <div class="acct-menu">
            @include('partials.account-links')
        </div>
    </details>
</nav>
<style>
  .office-nav .acct { position: relative; }
  .office-nav .acct summary { list-style: none; cursor: pointer; color: var(--muted); white-space: nowrap; }
  .office-nav .acct summary::-webkit-details-marker { display: none; }
  .office-nav .acct summary:hover, .office-nav .acct[open] summary { color: var(--ink); }
  .office-nav .acct summary:focus-visible { outline: 2px solid var(--teal-a); outline-offset: 2px; border-radius: 4px; }
  .office-nav .acct-menu { position: absolute; right: 0; top: calc(100% + 10px); z-index: 20; min-width: 190px; display: flex; flex-direction: column;
      padding: 6px; background: var(--card); border: 1px solid var(--line); border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,.18); }
  .office-nav .acct-menu a, .office-nav .acct-menu form button { display: block; width: 100%; text-align: left; padding: 7px 10px; border-radius: 6px; color: var(--ink); }
  .office-nav .acct-menu a:hover, .office-nav .acct-menu form button:hover { background: var(--bg); }
  .office-nav .acct-menu form { border-top: 1px solid var(--line); margin-top: 4px; padding-top: 4px; }
  .office-nav > a { white-space: nowrap; }
  .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
</style>
<script>
  (function () {
    var menu = document.getElementById('acct');
    document.addEventListener('click', function (e) { if (menu.open && !menu.contains(e.target)) menu.open = false; });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && menu.open) { menu.open = false; menu.querySelector('summary').focus(); }
    });
  })();
</script>
