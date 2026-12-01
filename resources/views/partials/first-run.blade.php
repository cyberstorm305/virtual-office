{{--
    First run: nobody in this office has connected a Mac yet, so the floor is empty. Point at the two things to
    do next. The office scripts remove it as soon as the feed has agents. $floating: true over the 3D canvas.
--}}
@if (! \App\Models\Device::exists())
    <section class="first-run{{ ($floating ?? false) ? ' floating' : '' }}" id="first-run" aria-labelledby="first-run-title">
        <h2 id="first-run-title">Your office is empty for now</h2>
        <p>Agents appear here once someone connects a Mac running Claude Code.</p>
        <div class="fr-actions">
            <a class="btn fr-primary" href="{{ route('connect') }}">Connect your Mac</a>
            @if (auth()->user()->is_admin)
                <a class="btn" href="{{ route('admin.people') }}">Invite your team</a>
            @endif
        </div>
    </section>
    <style>
      .first-run { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 18px 20px; }
      .first-run.floating { position: fixed; z-index: 4; left: 50%; top: 50%; transform: translate(-50%, -50%); width: min(420px, calc(100vw - 32px));
          text-align: center; box-shadow: 0 10px 30px rgba(0,0,0,.18); }
      .first-run h2 { font-size: 17px; margin: 0 0 6px; font-weight: 700; }
      .first-run p { margin: 0 0 14px; color: var(--muted); font-size: 14px; }
      .first-run .fr-actions { display: flex; flex-wrap: wrap; gap: 8px; }
      .first-run.floating .fr-actions { justify-content: center; }
      .first-run .fr-primary { background: linear-gradient(90deg, var(--teal-a), var(--teal-b)); color: #0a1c26; border-color: transparent; font-weight: 600; }
    </style>
@endif
