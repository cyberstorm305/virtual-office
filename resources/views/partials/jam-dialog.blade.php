{{-- The office Jam dialog (3D page); driven by public/js/office/music.js. Links and the album art are set from JS only after their host re-check. --}}
<style>
  #jam-dlg { text-align: center; }
  #jam-dlg h2 { font-size: 16px; margin: 0 0 4px; }
  #jam-dlg .jam-label { font-weight: 600; word-break: break-word; }
  #jam-dlg .jam-join { display: block; margin: 14px 0 12px; padding: 10px 12px; font-weight: 600; border-radius: 8px; text-align: center;
                       background: linear-gradient(90deg, var(--teal-a), var(--teal-b)); color: #0a1c26; text-decoration: none; }
  #jam-dlg .jam-qr { width: 180px; height: 180px; border-radius: 10px; background: #fff; padding: 8px; display: block; margin: 0 auto; }
  #jam-dlg .jam-by { color: var(--muted); font-size: 12.5px; margin-top: 10px; }
  #jam-dlg .dlg-actions { margin-top: 14px; }
  #jam-dlg .dlg-actions button { text-align: center; }
  #jam-dlg a.jam-change { color: var(--teal-a); font-weight: 600; font-size: 13px; }
  #jam-dlg .np { display: flex; gap: 12px; align-items: center; text-align: left; margin: 6px 0 14px; padding: 10px; border: 1px solid var(--line); border-radius: 10px; }
  #jam-dlg .np[hidden], #jam-dlg .np-art[hidden], #jam-dlg .np-open[hidden] { display: none; }
  #jam-dlg .np-art { width: 72px; height: 72px; border-radius: 6px; flex: none; object-fit: cover; background: var(--line); }
  #jam-dlg .np-text { min-width: 0; flex: 1; }
  #jam-dlg .np-state { font-size: 11px; font-weight: 700; letter-spacing: .06em; color: var(--teal-a); text-transform: uppercase; }
  #jam-dlg .np-title { font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  #jam-dlg .np-artists { color: var(--muted); font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  #jam-dlg .np-bar { height: 5px; border-radius: 3px; background: var(--line); margin: 7px 0 3px; overflow: hidden; }
  #jam-dlg .np-bar span { display: block; height: 100%; width: 0; background: var(--teal-a); }
  #jam-dlg .np-foot { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: var(--muted); }
  #jam-dlg .np-open { color: var(--teal-a); font-weight: 600; }
  .roomsign.jamsign { font-size: 11.5px; padding: 3px 10px; opacity: .85; display: flex; align-items: center; gap: 7px; max-width: 280px; }
  .roomsign.jamsign .jam-track { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .roomsign.jamsign .jam-art { width: 26px; height: 26px; border-radius: 4px; flex: none; }
  .roomsign.jamsign .jam-art[hidden] { display: none; }
  .roomsign.jamsign.playing { padding-left: 4px; }
  .roomsign.jamsign.on { opacity: 1; border-color: var(--teal-a); }
  #jam-chip { border-color: var(--teal-a); max-width: 260px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
</style>
<dialog id="jam-dlg" aria-labelledby="jam-title">
  <h2 id="jam-title">🎵 Office Jam</h2>
  <div id="jam-on" hidden>
    <div class="jam-label" id="jam-label"></div>
    <a class="jam-join" id="jam-join" target="_blank" rel="noopener noreferrer">Join the office Jam</a>
  </div>
  <div class="np" id="np" hidden>
    <img class="np-art" id="np-art" width="72" height="72" alt="" referrerpolicy="no-referrer" hidden>
    <div class="np-text">
      <div class="np-state" id="np-state"></div>
      <div class="np-title" id="np-title"></div>
      <div class="np-artists" id="np-artists"></div>
      <div class="np-bar"><span id="np-fill"></span></div>
      <div class="np-foot"><span id="np-time"></span><a class="np-open" id="np-open" target="_blank" rel="noopener noreferrer" hidden>Open in Spotify</a></div>
    </div>
  </div>
  <div id="jam-qrbox" hidden>
    <img class="jam-qr" id="jam-qr" width="180" height="180" alt="QR code to join the office Jam">
    <div class="jam-by" id="jam-by"></div>
  </div>
  <p id="jam-off" class="dlg-note">No Jam running — ask an admin to share one.</p>
  @if (auth()->user()->is_admin)
    <p><a class="jam-change" href="{{ route('admin.music') }}">Change</a></p>
  @endif
  <div class="dlg-actions"><button type="button" id="jam-close">Close</button></div>
</dialog>
