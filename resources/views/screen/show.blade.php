<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $settings['theme'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $event->title }}</title>
    <link rel="icon" href="{{ \Iquesters\UserInterface\Support\Assets::faviconUrl() }}">
    <style>
        :root { --bg: #0b1020; --card: #18203a; --text: #f8fafc; --muted: #a5b0c8; --accent: #fbbf24; }
        [data-theme="light"] { --bg: #f5f7fb; --card: #ffffff; --text: #111827; --muted: #5b6478; --accent: #b45309; }
        * { box-sizing: border-box; }
        html, body { margin: 0; height: 100%; background: var(--bg); color: var(--text); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; overflow: hidden; }
        .screen { display: grid; grid-template-rows: auto 1fr auto; height: 100vh; padding: 3vh 4vw; gap: 3vh; }
        header { display: flex; justify-content: space-between; align-items: flex-start; gap: 3vw; }
        .org { color: var(--muted); font-size: 1.6vw; }
        h1 { margin: .3vh 0 0; font-size: 3.4vw; line-height: 1.15; font-weight: 700; }
        .rating { text-align: right; white-space: nowrap; }
        .rating .score { font-size: 4vw; font-weight: 700; color: var(--accent); }
        .rating .count { color: var(--muted); font-size: 1.3vw; }
        main { display: grid; grid-template-columns: 1fr auto; gap: 3vw; min-height: 0; }
        .stage { position: relative; min-height: 0; }
        .scene { position: absolute; inset: 0; display: flex; flex-direction: column; justify-content: center; opacity: 0; transition: opacity .8s ease; }
        .scene.on { opacity: 1; }
        .slide h2 { font-size: 4.2vw; margin: 0 0 2vh; line-height: 1.15; }
        .slide p { font-size: 2.4vw; color: var(--muted); margin: 0; white-space: pre-line; line-height: 1.4; }
        .wall-title { font-size: 1.6vw; color: var(--muted); margin: 0 0 2vh; text-transform: uppercase; letter-spacing: .08em; }
        .posts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 2vw; }
        .post { background: var(--card); border-radius: 1.2vw; padding: 2.2vh 2vw; box-shadow: 0 .4vw 1.6vw rgba(0, 0, 0, .18); }
        .post .text { font-size: 1.9vw; line-height: 1.4; margin: 0 0 1.4vh; display: -webkit-box; -webkit-line-clamp: 5; -webkit-box-orient: vertical; overflow: hidden; white-space: pre-line; }
        .post .who { color: var(--muted); font-size: 1.3vw; }
        .post .stars { color: var(--accent); margin-left: .6vw; }
        aside { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1.5vh; width: 22vw; }
        aside .qr { background: #fff; padding: 1vw; border-radius: 1vw; }
        aside .qr img, aside .qr canvas { width: 17vw !important; height: 17vw !important; display: block; }
        aside .hint { font-size: 1.6vw; font-weight: 600; text-align: center; }
        footer { display: flex; justify-content: space-between; color: var(--muted); font-size: 1.2vw; }
        .empty { font-size: 2.6vw; color: var(--muted); }
        .offline { color: var(--accent); }
    </style>
</head>
<body>
<div class="screen">
    <header>
        <div>
            <div class="org" id="org">{{ $event->organisation?->name }}</div>
            <h1 id="message">{{ $settings['message'] ?: $event->title }}</h1>
        </div>
        <div class="rating" id="rating" hidden>
            <div class="score"><span id="score"></span> ★</div>
            <div class="count" id="count"></div>
        </div>
    </header>
    <main>
        <div class="stage" id="stage" aria-live="polite"></div>
        <aside id="qr-box" hidden>
            <div class="qr" id="qr" aria-label="QR code to give feedback"></div>
            <div class="hint">Scan to give feedback</div>
        </aside>
    </main>
    <footer>
        <span id="when">{{ $event->localStart()->format(\Iquesters\Foundation\Support\LocalTime::style('long')) }}</span>
        <span id="status"></span>
    </footer>
</div>

@if (class_exists(\Iquesters\UserInterface\Support\VendorLibraries::class) && method_exists(\Iquesters\UserInterface\Support\VendorLibraries::class, 'script'))
    {!! \Iquesters\UserInterface\Support\VendorLibraries::script('qrcodejs') !!}
@else
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
@endif
<script>
(() => {
    // The screen goes round its scenes (each slide, then the wall a few comments at a time)
    // and asks for what's new every 15 seconds; a failed ask keeps the last data showing.
    const DATA_URL = @json($dataUrl);
    const PER_PAGE = 4;
    const $ = (id) => document.getElementById(id);
    let data = null, scenes = [], index = -1, timer = null, timerSecs = null, qrFor = null;

    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };

    function build() {
        const list = [];
        (data.slides || []).forEach((s) => {
            const node = el('div', 'scene slide');
            node.append(el('h2', null, s.title));
            if (s.text) node.append(el('p', null, s.text));
            list.push(node);
        });
        const posts = data.wall || [];
        for (let i = 0; i < posts.length; i += PER_PAGE) {
            const node = el('div', 'scene');
            node.append(el('div', 'wall-title', 'What people are saying'));
            const grid = el('div', 'posts');
            posts.slice(i, i + PER_PAGE).forEach((p) => {
                const card = el('div', 'post');
                card.append(el('p', 'text', p.text));
                const who = el('div', 'who', '— ' + p.who);
                if (p.rating) who.append(el('span', 'stars', '★ ' + p.rating));
                card.append(who);
                grid.append(card);
            });
            node.append(grid);
            list.push(node);
        }
        if (!list.length) {
            const node = el('div', 'scene');
            node.append(el('div', 'empty', data.feedback_url ? 'Scan the code and tell us how it was.' : 'Welcome!'));
            list.push(node);
        }
        return list;
    }

    function render() {
        $('message').textContent = data.message || data.title;
        $('org').textContent = data.organisation || '';
        $('when').textContent = data.when || '';
        document.documentElement.dataset.theme = data.theme || 'dark';
        if (data.rating) {
            $('rating').hidden = false;
            $('score').textContent = data.rating.average;
            $('count').textContent = data.rating.responses + (data.rating.responses === 1 ? ' rating' : ' ratings');
        } else {
            $('rating').hidden = true;
        }
        $('qr-box').hidden = !data.feedback_url;
        if (data.feedback_url && qrFor !== data.feedback_url && window.QRCode) {
            $('qr').innerHTML = '';
            new QRCode($('qr'), { text: data.feedback_url, width: 512, height: 512, correctLevel: QRCode.CorrectLevel.M });
            qrFor = data.feedback_url;
        }
        const stage = $('stage');
        const current = scenes[index] ? scenes[index].textContent : null;
        scenes = build();
        stage.replaceChildren(...scenes);
        // Stay on the same scene when it is still there.
        index = Math.max(0, scenes.findIndex((s) => s.textContent === current));
        scenes[index].classList.add('on');
    }

    function next() {
        if (!scenes.length) return;
        scenes[index]?.classList.remove('on');
        index = (index + 1) % scenes.length;
        scenes[index].classList.add('on');
    }

    async function load() {
        try {
            const res = await fetch(DATA_URL, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (res.status === 404) { $('status').textContent = 'This screen is off.'; return; }
            const body = await res.json();
            data = body.data;
            render();
            $('status').textContent = '';
            const secs = Math.max(5, data.seconds || 10);
            if (secs !== timerSecs) {
                clearInterval(timer);
                timer = setInterval(next, secs * 1000);
                timerSecs = secs;
            }
        } catch (e) {
            $('status').innerHTML = '<span class="offline">Reconnecting…</span>';
        }
    }

    load();
    setInterval(load, 15000);
})();
</script>
</body>
</html>
