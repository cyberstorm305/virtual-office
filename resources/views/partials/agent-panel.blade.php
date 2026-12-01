{{-- The agent click panel; driven by public/js/office/controls.js on both the 3D and the 2D page. --}}
<dialog id="dlg" aria-labelledby="dlg-name">
  <div class="dlg-top">
    <div class="avatar" id="dlg-pic" aria-hidden="true"></div>
    <div>
      <div class="dlg-name" id="dlg-name"></div>
      <div class="dlg-where" id="dlg-owner"></div>
      <div class="dlg-where" id="dlg-where"></div>
      <span class="chip" id="dlg-chip"></span>
    </div>
  </div>
  <div class="dlg-actions">
    <button type="button" class="primary" id="dlg-open" hidden>Open in Terminal</button>
    <button type="button" id="dlg-park" hidden>☕ Send to break room</button>
    <button type="button" class="danger" id="dlg-close" hidden>Stop agent</button>
    <button type="button" id="dlg-cancel">Close</button>
  </div>
  <div class="dlg-note" id="dlg-helperless" hidden>
    Only available on the Mac running this agent.
    <a href="http://localhost:7777" target="_blank" rel="noopener noreferrer">Open local office</a>
    <div>Type localhost:7777 in your address bar to use the controls there.</div>
  </div>
  <div class="dlg-note" id="dlg-info" hidden>Only its owner can open, stop or park this agent.</div>
  <div class="dlg-msg" id="dlg-msg" aria-live="polite"></div>
</dialog>
