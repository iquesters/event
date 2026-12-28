<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    {{-- Always the event's own time zone, whoever opens it. --}}
    <meta name="iq-local-time" content="off">
    <title>{{ $event->title }}</title>
    <link rel="icon" href="{{ \Iquesters\UserInterface\Support\Assets::faviconUrl() }}">
    <style>
        :root { --bg: #0b1020; --card: #18203a; --text: #f8fafc; --muted: #a5b0c8; --accent: #fbbf24; --now: #34d399; --off: #f87171; }
        * { box-sizing: border-box; }
        html, body { margin: 0; height: 100%; background: var(--bg); color: var(--text); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; overflow: hidden; }
        .screen { display: grid; grid-template-rows: auto 1fr; height: 100vh; padding: 3vh 3vw; gap: 3vh; }
        header { display: flex; justify-content: space-between; align-items: flex-start; gap: 3vw; }
        h1 { margin: 0; font-size: 3vw; line-height: 1.15; font-weight: 700; }
        .clock { text-align: right; white-space: nowrap; font-size: 3vw; font-weight: 700; font-variant-numeric: tabular-nums; }
        .status { font-size: 1.1vw; font-weight: 400; color: var(--accent); min-height: 1.4em; }
        main { display: grid; grid-template-columns: 3fr 2fr; gap: 3vw; min-height: 0; }
        /* --fit: smaller until every room is on the screen (fit()); nobody can scroll a TV. */
        #rooms { --fit: 1; display: grid; grid-template-columns: minmax(0, 1fr); align-content: safe center; gap: calc(3vh * var(--fit)) 1.5vw; min-height: 0; overflow: hidden; }
        #rooms.pairs { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .room { background: var(--card); border-radius: 1.2vw; padding: calc(2.5vh * var(--fit)) 2vw; }
        .name { color: var(--muted); font-size: calc(1.5vw * var(--fit)); margin-bottom: calc(1vh * var(--fit)); }
        .label { font-size: 1.3vw; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--muted); }
        .room .label { font-size: calc(1.3vw * var(--fit)); }
        .now .label { color: var(--now); }
        .now .title { font-size: calc(3.4vw * var(--fit)); font-weight: 700; line-height: 1.15; overflow-wrap: anywhere; }
        .now .who { font-size: calc(1.9vw * var(--fit)); color: var(--muted); margin-top: calc(.6vh * var(--fit)); }
        .next { margin-top: calc(2vh * var(--fit)); }
        .next .title { font-size: calc(2vw * var(--fit)); overflow-wrap: anywhere; }
        .next .who { font-size: calc(1.4vw * var(--fit)); color: var(--muted); }
        .many .now .title { font-size: calc(2.3vw * var(--fit)); }
        .many .now .who { font-size: calc(1.4vw * var(--fit)); }
        .many .next .title { font-size: calc(1.6vw * var(--fit)); }
        #day { display: flex; flex-direction: column; min-height: 0; }
        #sessions { overflow: hidden; min-height: 0; flex: 1; position: relative; }
        .session { display: grid; grid-template-columns: auto 1fr; gap: 0 1.2vw; padding: 1.1vh 0; border-top: 1px solid rgba(165, 176, 200, .25); font-size: 1.4vw; }
        .session .at { color: var(--muted); white-space: nowrap; font-variant-numeric: tabular-nums; min-width: 8vw; }
        .session .what { overflow-wrap: anywhere; }
        .session .where { color: var(--muted); font-size: 1.1vw; }
        .session.over { opacity: .4; }
        .session.cancelled .title { text-decoration: line-through; }
        .session.live .title { font-weight: 700; color: var(--now); }
        .off { color: var(--off); }
        /* A phone, or a narrow window. */
        @media (max-width: 800px) {
            html, body { overflow: auto; }
            .screen { height: auto; min-height: 100vh; padding: 1.25rem; }
            main, #rooms.pairs { grid-template-columns: minmax(0, 1fr); }
            h1, .clock { font-size: 1.4rem; }
            .now .title, .many .now .title { font-size: 1.4rem; }
            .next .title, .many .next .title, .session { font-size: 1rem; }
            .name, .label, .room .label, .now .who, .many .now .who, .next .who, .session .where, .status { font-size: .85rem; }
            .session .at { min-width: 5rem; }
        }
    </style>
</head>
<body>
<div class="screen">
    <header>
        <h1 id="title">{{ $event->title }}</h1>
        <div class="clock"><span id="clock"></span><div class="status" id="status" aria-live="polite"></div></div>
    </header>
    <main>
        <div id="rooms" aria-live="polite"></div>
        <div id="day">
            <div class="label" id="day-label"></div>
            <div id="sessions"></div>
        </div>
    </main>
</div>
<script>
(() => {
    // Asks for the agenda every 15 seconds; when that fails, the last one stays. Every text goes in as text, never as HTML.
    const DATA_URL = @json($dataUrl), CLOCK = @json(\Iquesters\Foundation\Support\LocalTime::clock());
    const $ = (id) => document.getElementById(id);
    let data = @json($agenda), ahead = 0;
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = text; return n; };

    // In the event's own time zone. The clock follows the server's time: a TV's own is often wrong.
    const time = (when) => {
        const p = {};
        new Intl.DateTimeFormat('en-US', { timeZone: data.timezone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(when)).forEach((x) => { p[x.type] = x.value; });
        const hour = parseInt(p.hour, 10);
        return CLOCK === '24' ? p.hour + ':' + p.minute : ((hour % 12) || 12) + ':' + p.minute + ' ' + (hour < 12 ? 'AM' : 'PM');
    };
    const tick = () => { $('clock').textContent = time(Date.now() + ahead); };
    const who = (s, room) => [(s.speakers || []).join(', '), room].filter(Boolean).join(' · ');

    function roomBox(room) {
        const box = el('section', 'room');
        if (room.now) {
            const now = el('div', 'now');
            now.append(el('div', 'label', 'Now'), el('div', 'title', room.now.title));
            const text = who(room.now, room.name);
            if (text) now.append(el('div', 'who', text));
            box.append(now);
        } else if (room.name) {
            box.append(el('div', 'name', room.name));
        }
        if (room.next) {
            const next = el('div', 'next');
            next.append(el('div', 'label', 'Next · ' + (room.next.soon ? 'Soon' : time(room.next.starts_at))), el('div', 'title', room.next.title));
            const text = (room.next.speakers || []).join(', ');
            if (text) next.append(el('div', 'who', text));
            box.append(next);
        }
        return box;
    }

    function sessionRow(s) {
        const row = el('div', 'session' + (s.status === 'ended' ? ' over' : '') + (s.status === 'live' ? ' live' : '') + (s.status === 'cancelled' ? ' cancelled' : ''));
        const what = el('div', 'what');
        what.append(el('span', 'title', s.title));
        if (s.status === 'cancelled') what.append(' ', el('span', 'off', 'Cancelled'));
        const where = [s.planned_starts_at ? '(was ' + time(s.planned_starts_at) + ')' : '', s.room].filter(Boolean).join(' · ');
        if (where) what.append(el('div', 'where', where));
        row.append(el('div', 'at', time(s.starts_at)), what);
        return row;
    }

    /** The rooms as large as they fit, all of them. */
    function fit() {
        const box = $('rooms');
        for (let size = 1; size >= .3; size -= .04) {
            box.style.setProperty('--fit', size.toFixed(2));
            if (box.scrollHeight <= box.clientHeight) return;
        }
    }

    function draw() {
        document.title = data.title;
        $('title').textContent = data.title;
        // Only rooms with something on now or still to come.
        const rooms = data.rooms.filter((r) => r.now || r.next);
        $('rooms').className = (rooms.length > 1 ? 'many' : '') + (rooms.length > 3 ? ' pairs' : '');
        $('rooms').replaceChildren(...rooms.map(roomBox));
        $('day-label').textContent = data.day ? data.day.label : '';
        const rows = data.sessions.map(sessionRow);
        $('sessions').replaceChildren(...rows);
        // A long day: the finished ones above go out of view, so what is on or next is always seen.
        const first = data.sessions.findIndex((s) => s.status === 'live' || s.status === 'planned');
        if (first > 0) $('sessions').scrollTop = Math.max(0, rows[first - 1].offsetTop);
        tick();
        // Last: the header above has its height now.
        fit();
    }

    function take(fresh) {
        data = fresh;
        ahead = Date.parse(data.now) - Date.now();
        draw();
    }

    async function load() {
        try {
            const res = await fetch(DATA_URL, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            // A new link was made, or the agenda is off: this one shows nothing any more.
            if (res.status === 404) { location.reload(); return; }
            if (!res.ok) throw new Error(res.status);
            take((await res.json()).data);
            $('status').textContent = '';
        } catch (e) {
            $('status').textContent = 'Reconnecting…';
        }
    }

    take(data);
    window.addEventListener('resize', fit);
    setInterval(tick, 1000);
    setInterval(load, 15000);
})();
</script>
</body>
</html>
