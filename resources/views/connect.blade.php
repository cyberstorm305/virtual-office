@extends('layouts.app')

@section('title', 'Connect')
@section('heading', 'Connect your Mac')

@section('content')
    <section class="panel">
        <h2>Welcome to {{ config('app.name') }}, {{ auth()->user()->name }}</h2>
        <p class="hint">Two quick steps and your agents show up in the office.</p>
    </section>

    <section class="panel">
        <h2>Step 1 &middot; Download the Mac helper</h2>
        <a class="btn" href="{{ route('download.helper') }}" style="text-decoration:none;display:inline-block">Download for Mac</a>
    </section>

    <section class="panel">
        <h2>Step 2 &middot; Run it and paste this code:</h2>
        <div class="copy">
            <input type="text" readonly id="code" value="" aria-label="Pairing code" aria-live="polite"
                   style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:clamp(1.1rem,6vw,1.8rem);font-weight:700;letter-spacing:.08em;text-align:center;width:100%">
            <button type="button" class="btn" id="copy">Copy</button>
        </div>
        <p id="copyhint" class="hint" style="margin-top:8px" aria-live="polite"></p>
        <p id="state" class="hint" style="margin-top:12px" aria-live="polite">Getting your code...</p>
        <p id="expired" hidden style="margin-top:12px">
            <span>That code has expired.</span>
            <button type="button" class="btn" id="make">Make a new code</button>
        </p>
    </section>

    <section class="panel">
        <h2>How to run it</h2>
        <p class="hint">Installing or reinstalling the helper also brings in about the last month of your token history.</p>
        <ol class="hint" style="padding-left:20px;line-height:1.8">
            <li>Unzip the download.</li>
            <li>Open Terminal in that folder.</li>
            <li>Run <code>bash install.sh</code></li>
            <li>Paste the code when it asks.</li>
        </ol>
    </section>

    <p class="hint" style="text-align:center"><a href="{{ route('office', ['look' => 1]) }}" style="color:inherit">Just look around for now &rarr;</a></p>

    <script>
        (function () {
            var token = @json(csrf_token());
            var codeEl = document.getElementById('code');
            var stateEl = document.getElementById('state');
            var expiredEl = document.getElementById('expired');
            var pollTimer = null;
            var expiryTimer = null;

            function stop() {
                if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
                if (expiryTimer) { clearTimeout(expiryTimer); expiryTimer = null; }
            }

            function poll() {
                fetch(@json(route('connect.status')), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { if (!r.ok) { throw new Error('failed'); } return r.json(); })
                    .then(function (d) {
                        if (d.connected) {
                            stop();
                            stateEl.textContent = 'Connected! Opening the office...';
                            // This browser now has a Mac: the office may look for its helper on localhost.
                            try { localStorage.setItem('vo.helperPaired', '1'); } catch (e) {}
                            window.location.href = @json(route('office'));
                        }
                    })
                    .catch(function () {});
            }

            function expire() {
                stop();
                codeEl.value = '';
                stateEl.textContent = '';
                expiredEl.hidden = false;
            }

            // fresh: "Make a new code". Otherwise a code this browser already has (another tab) is reused.
            function makeCode(fresh) {
                stop();
                expiredEl.hidden = true;
                stateEl.textContent = 'Getting your code...';
                fetch(@json(route('connect.code')), {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify({ fresh: fresh === true }),
                }).then(function (r) { if (!r.ok) { throw new Error('failed'); } return r.json(); }).then(function (d) {
                    codeEl.value = d.code;
                    stateEl.textContent = '⏳ Waiting for your Mac to connect…';
                    pollTimer = setInterval(poll, 2000);
                    expiryTimer = setTimeout(expire, Math.max(1, d.expiresIn) * 1000);
                }).catch(function () { stateEl.textContent = "Couldn't make a code. Refresh to try again."; });
            }

            document.getElementById('make').addEventListener('click', function () { makeCode(true); });
            var copyBtn = document.getElementById('copy');
            var copyHint = document.getElementById('copyhint');
            var copyTimer = null;
            copyBtn.addEventListener('click', function () {
                codeEl.select();
                copyHint.textContent = '';
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(codeEl.value).then(function () {
                        copyBtn.textContent = 'Copied \u2713';
                        if (copyTimer) { clearTimeout(copyTimer); }
                        copyTimer = setTimeout(function () { copyBtn.textContent = 'Copy'; copyTimer = null; }, 2000);
                    }).catch(function () { copyHint.textContent = 'Press \u2318C to copy'; });
                } else {
                    copyHint.textContent = 'Press \u2318C to copy';
                }
            });
            makeCode(false);
        })();
    </script>
@endsection
