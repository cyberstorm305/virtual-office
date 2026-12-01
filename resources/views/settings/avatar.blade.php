@extends('layouts.app')

@section('title', 'My avatar')
@section('heading', 'My avatar')

@section('content')
    <section class="panel">
        <div style="display:flex;flex-wrap:wrap;gap:24px">
            <div id="preview" style="flex:0 0 160px" aria-label="Avatar preview" role="img"></div>
            <div id="preview3d" style="flex:0 0 200px;border-radius:14px;overflow:hidden;height:260px" aria-label="3D avatar preview" role="img" hidden></div>
            <div style="flex:1 1 300px;min-width:0">
                <div id="controls"></div>
                <div class="actions" style="margin-top:16px">
                    <button type="button" class="btn" id="save">Save</button>
                    <button type="button" class="btn ghost" id="random">Randomise</button>
                </div>
                <p id="msg" class="hint" style="margin-top:10px" aria-live="polite"></p>
            </div>
        </div>
    </section>

    <script>
        (function () {
            var ENUMS = @json($enums);
            var BOOLS = ['glasses', 'headphones', 'beard', 'hat'];
            var LABELS = { skin: 'Skin', hairStyle: 'Hair style', hairColor: 'Hair colour', top: 'Top', glasses: 'Glasses', headphones: 'Headphones', beard: 'Beard', hat: 'Hat' };
            var STYLES = ['Short', 'Long', 'Bun', 'Spiky', 'Bald'];
            var look = @json($look);
            var token = @json(csrf_token());
            var NS = 'http://www.w3.org/2000/svg';
            var controls = document.getElementById('controls');
            var preview = document.getElementById('preview');
            var msg = document.getElementById('msg');

            function el(name, attrs) {
                var e = document.createElementNS(NS, name);
                for (var k in attrs) { e.setAttribute(k, attrs[k]); }
                return e;
            }

            function drawPreview() {
                var svg = el('svg', { viewBox: '0 0 100 120', width: '160', height: '192' });
                var hc = look.hairColor, st = look.hairStyle;
                if (st === 1) { svg.appendChild(el('rect', { x: 26, y: 26, width: 48, height: 52, rx: 20, fill: hc })); }
                svg.appendChild(el('rect', { x: 22, y: 76, width: 56, height: 40, rx: 14, fill: look.top }));
                svg.appendChild(el('rect', { x: 43, y: 64, width: 14, height: 16, fill: look.skin }));
                svg.appendChild(el('ellipse', { cx: 50, cy: 46, rx: 22, ry: 25, fill: look.skin }));
                if (look.beard) { svg.appendChild(el('path', { d: 'M30 52 Q50 86 70 52 Q50 64 30 52Z', fill: hc })); }
                if (st === 0 || st === 1) { svg.appendChild(el('path', { d: 'M27 44 Q28 20 50 20 Q72 20 73 44 Q60 32 50 32 Q40 32 27 44Z', fill: hc })); }
                if (st === 2) {
                    svg.appendChild(el('circle', { cx: 50, cy: 14, r: 10, fill: hc }));
                    svg.appendChild(el('path', { d: 'M27 44 Q28 20 50 20 Q72 20 73 44 Q60 32 50 32 Q40 32 27 44Z', fill: hc }));
                }
                if (st === 3) { svg.appendChild(el('path', { d: 'M27 44 L30 14 L40 28 L50 10 L60 28 L70 14 L73 44 Q60 32 50 32 Q40 32 27 44Z', fill: hc })); }
                svg.appendChild(el('circle', { cx: 41, cy: 48, r: 2.4, fill: '#1a1a1a' }));
                svg.appendChild(el('circle', { cx: 59, cy: 48, r: 2.4, fill: '#1a1a1a' }));
                if (look.glasses) {
                    svg.appendChild(el('circle', { cx: 41, cy: 48, r: 7, fill: 'none', stroke: '#1a1a1a', 'stroke-width': 1.6 }));
                    svg.appendChild(el('circle', { cx: 59, cy: 48, r: 7, fill: 'none', stroke: '#1a1a1a', 'stroke-width': 1.6 }));
                    svg.appendChild(el('line', { x1: 48, y1: 48, x2: 52, y2: 48, stroke: '#1a1a1a', 'stroke-width': 1.6 }));
                }
                if (look.hat) {
                    svg.appendChild(el('rect', { x: 24, y: 24, width: 52, height: 6, rx: 3, fill: '#333' }));
                    svg.appendChild(el('path', { d: 'M32 26 Q50 -2 68 26Z', fill: '#444' }));
                }
                if (look.headphones) {
                    svg.appendChild(el('path', { d: 'M26 48 Q26 16 50 16 Q74 16 74 48', fill: 'none', stroke: '#222', 'stroke-width': 4 }));
                    svg.appendChild(el('rect', { x: 20, y: 42, width: 9, height: 16, rx: 4, fill: '#222' }));
                    svg.appendChild(el('rect', { x: 71, y: 42, width: 9, height: 16, rx: 4, fill: '#222' }));
                }
                preview.textContent = '';
                preview.appendChild(svg);
                // the 3D preview (/js/office/preview.js) follows the same look
                window.__avatarLook = look;
                document.dispatchEvent(new CustomEvent('avatar:change', { detail: look }));
            }

            function group(name) {
                var wrap = document.createElement('div');
                wrap.style.margin = '0 0 14px';
                var label = document.createElement('div');
                label.className = 'hint';
                label.textContent = LABELS[name];
                wrap.appendChild(label);
                var row = document.createElement('div');
                row.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;margin-top:6px';
                wrap.appendChild(row);
                return { wrap: wrap, row: row };
            }

            function build() {
                controls.textContent = '';
                ['skin', 'hairColor', 'top'].forEach(function (name) {
                    var g = group(name);
                    ENUMS[name].forEach(function (c) {
                        var b = document.createElement('button');
                        b.type = 'button';
                        b.setAttribute('aria-label', LABELS[name] + ' ' + c);
                        b.setAttribute('aria-pressed', look[name] === c ? 'true' : 'false');
                        b.style.cssText = 'width:30px;height:30px;border-radius:50%;cursor:pointer;background:' + c + ';border:3px solid ' + (look[name] === c ? 'var(--text)' : 'var(--panel-border)');
                        b.addEventListener('click', function () { look[name] = c; refresh(); });
                        g.row.appendChild(b);
                    });
                    controls.appendChild(g.wrap);
                });
                var gs = group('hairStyle');
                ENUMS.hairStyle.forEach(function (n) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = look.hairStyle === n ? 'btn' : 'btn ghost';
                    b.setAttribute('aria-pressed', look.hairStyle === n ? 'true' : 'false');
                    b.textContent = STYLES[n];
                    b.addEventListener('click', function () { look.hairStyle = n; refresh(); });
                    gs.row.appendChild(b);
                });
                controls.appendChild(gs.wrap);
                var gt = group('glasses');
                gt.wrap.firstChild.textContent = 'Extras';
                BOOLS.forEach(function (name) {
                    var l = document.createElement('label');
                    l.style.cssText = 'display:flex;align-items:center;gap:6px;font-size:.85rem';
                    var c = document.createElement('input');
                    c.type = 'checkbox';
                    c.checked = !!look[name];
                    c.addEventListener('change', function () { look[name] = c.checked; drawPreview(); });
                    l.appendChild(c);
                    l.appendChild(document.createTextNode(LABELS[name]));
                    gt.row.appendChild(l);
                });
                controls.appendChild(gt.wrap);
            }

            function refresh() { build(); drawPreview(); }

            function pick(a) { return a[Math.floor(Math.random() * a.length)]; }

            document.getElementById('random').addEventListener('click', function () {
                look = {
                    skin: pick(ENUMS.skin), hairStyle: pick(ENUMS.hairStyle), hairColor: pick(ENUMS.hairColor), top: pick(ENUMS.top),
                    glasses: Math.random() < 0.4, headphones: Math.random() < 0.3, beard: Math.random() < 0.25, hat: Math.random() < 0.2
                };
                msg.textContent = '';
                refresh();
            });

            document.getElementById('save').addEventListener('click', function () {
                msg.textContent = 'Saving...';
                fetch(@json(route('settings.avatar.update')), {
                    method: 'PUT', credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify(look)
                }).then(function (r) { if (!r.ok) { throw new Error('failed'); } return r.json(); })
                  .then(function () { msg.textContent = 'Saved.'; })
                  .catch(function () { msg.textContent = "Couldn't save. Try again."; });
            });

            refresh();
        })();
    </script>
    @include('partials.office-importmap')
    <script type="module" src="/js/office/preview.js?v={{ config('office.revision') }}"></script>
@endsection
