<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $settings['theme'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $event->title }}</title>
    <link rel="icon" href="{{ \Iquesters\UserInterface\Support\Assets::faviconUrl() }}">
    <style>
        /* --u: a hundredth of the screen's longer side, less when it isn't 16:9. Everything is measured in it. */
        :root { --u: min(1vw, 1.7778vh); --bg: #0b1020; --text: #f8fafc; --muted: #a5b0c8; --star: #fbbf24; --star-off: rgba(255, 255, 255, .22); --panel: #18203a;
            --card-text: #f8fafc; --card-muted: #a5b0c8; --card-light: rgba(255, 255, 255, .3); --card-shadow: rgba(0, 0, 0, .45); --card: #2b3a6e; --side: #141c3a; --card-1: #1f4f6b; --side-1: #0d2937; --card-2: #4a3274; --side-2: #24163d; }
        [data-theme="light"] { --bg: #f5f7fb; --text: #111827; --muted: #5b6478; --star: #e09a00; --star-off: #d6dae4; --panel: #fff; --card-text: #111827; --card-muted: #5b6478; --card-light: rgba(255, 255, 255, .9); --card-shadow: rgba(17, 24, 39, .28); --card: #dfe6f8; --side: #a9b6d8; --card-1: #d8eef0; --side-1: #9cc4c8; --card-2: #f8ead0; --side-2: #d8bf92; }
        * { box-sizing: border-box; }
        html, body { margin: 0; height: 100%; background: var(--bg); color: var(--text); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; overflow: hidden; }
        .screen { position: relative; isolation: isolate; display: grid; grid-template: "about side" auto "stage side" minmax(0, 1fr) "foot foot" auto / minmax(0, 1fr) auto; height: 100vh; padding: calc(var(--u) * 2.2) calc(var(--u) * 3.6) calc(var(--u) * 1.3); gap: calc(var(--u) * 3.4) calc(var(--u) * 4.4); }
        .about { grid-area: about; display: flex; align-items: center; gap: calc(var(--u) * 2.2); min-width: 0; }
        .cover { flex: none; width: calc(var(--u) * 17); aspect-ratio: 16 / 9; object-fit: cover; border-radius: calc(var(--u) * 1.4); box-shadow: 0 0 0 calc(var(--u) * .18) rgba(255, 255, 255, .28), 0 calc(var(--u) * .8) calc(var(--u) * 2.4) rgba(0, 0, 0, .3); }
        h1 { margin: 0; font-size: calc(var(--u) * 3); line-height: 1.12; font-weight: 700; letter-spacing: -.025em; overflow-wrap: anywhere; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; }
        .when { margin-top: calc(var(--u) * .6); font-size: calc(var(--u) * 1.35); font-weight: 600; }
        .org { margin-top: calc(var(--u) * .25); color: var(--muted); font-size: calc(var(--u) * 1.25); font-weight: 500; }
        /* Five stars, filled up to the rating (--r). */
        .stars { display: inline-block; height: 1em; width: 5.4em; background: linear-gradient(90deg, var(--star) calc(var(--r, 0) * 20%), var(--star-off) 0); -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M12 1.9l3 6.3 6.9.9-5.1 4.8 1.3 6.9L12 17.5l-6.1 3.3 1.3-6.9L2.1 9.1l6.9-.9z' stroke='%23000' stroke-width='1.6' stroke-linejoin='round'/%3E%3C/svg%3E") 0 0 / 20% 100% repeat-x; mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M12 1.9l3 6.3 6.9.9-5.1 4.8 1.3 6.9L12 17.5l-6.1 3.3 1.3-6.9L2.1 9.1l6.9-.9z' stroke='%23000' stroke-width='1.6' stroke-linejoin='round'/%3E%3C/svg%3E") 0 0 / 20% 100% repeat-x; }
        .rating { flex: none; display: flex; align-items: center; justify-content: center; gap: calc(var(--u) * .8); padding: calc(var(--u) * 1.1) calc(var(--u) * .8); border-radius: calc(var(--u) * 1.6); background: var(--panel-solid, var(--panel)); white-space: nowrap; }
        .rating[hidden] { display: none; }
        /* The face of a rating: an emoji, or the app's own picture (window.ratingFaces in screen/look). */
        .emoji { flex: none; display: block; font-size: calc(var(--u) * 2.5); line-height: 1; }
        .emoji img { display: block; width: 1em; height: 1em; }
        /* A picture becomes a ball: light at the top, shade below, a shadow behind it. */
        .ball { position: relative; width: 1em; height: 1em; border-radius: 50%; }
        .ball .round { position: absolute; inset: 0; border-radius: 50%; overflow: hidden; }
        .ball .round::after { content: ""; position: absolute; inset: 0; border-radius: 50%; background: radial-gradient(circle at 33% 22%, rgba(255, 255, 255, .8), rgba(255, 255, 255, 0) 27%), radial-gradient(circle at 40% 33%, rgba(120, 45, 0, 0) 45%, rgba(120, 45, 0, .62) 100%); }
        .ball::before { content: ""; position: absolute; inset: 22% -14% -26% 6%; border-radius: 50%; background: radial-gradient(closest-side, rgba(0, 0, 0, .5), rgba(0, 0, 0, 0)); }
        .rating .emoji { font-size: calc(var(--u) * 2.9); }
        .rating .score { font-size: calc(var(--u) * 2.7); line-height: 1; font-weight: 700; letter-spacing: -.03em; }
        .rating .stars { display: block; font-size: calc(var(--u) * 1); }
        .rating .count { margin-top: calc(var(--u) * .4); color: var(--muted); font-size: calc(var(--u) * .95); font-weight: 500; }
        .stage { grid-area: stage; position: relative; min-height: 0; margin-bottom: calc(var(--u) * 1.2); }
        .scene { position: absolute; inset: 0; display: flex; flex-direction: column; justify-content: center; opacity: 0; transition: opacity .8s ease; }
        .scene.on { opacity: 1; }
        .slide h2 { font-size: calc(var(--u) * 4.2); font-weight: 700; letter-spacing: -.025em; margin: 0 0 calc(var(--u) * 1.4); line-height: 1.1; }
        .slide p { font-size: calc(var(--u) * 2.1); color: var(--muted); margin: 0; white-space: pre-line; line-height: 1.45; }
        /* The live wall: the heading stays, small cards float up below it. They are solid blocks: a lit front, and
           their side and their underside, which is the front repeated step by step behind itself (--lean: to which side). */
        .wall { justify-content: flex-start; }
        .wall-title { flex: none; margin: 0 0 calc(var(--u) * .9); font-size: calc(var(--u) * 1.4); font-weight: 600; letter-spacing: -.01em; }
        .flow { position: relative; flex: 1; min-height: 0; margin: 0 calc(var(--u) * -3.6); overflow: hidden; -webkit-mask-image: linear-gradient(transparent, #000 10%, #000 86%, transparent); mask-image: linear-gradient(transparent, #000 10%, #000 86%, transparent); }
        .space { position: absolute; inset: 0 3vw 0 3.1vw; perspective: 72vw; }
        .post { position: absolute; top: 0; padding: calc(var(--u) * 1.1) calc(var(--u) * .5) calc(var(--u) * 1); transform-style: preserve-3d; will-change: transform; transition: opacity .7s ease; }
        .post.gone { opacity: 0; }
        /* On the block's edge, at another place on each (--x, --y), in front of it. */
        .post .emoji { position: absolute; left: var(--x); top: var(--y); margin: calc(var(--u) * -1.35) 0 0 calc(var(--u) * -1.35); font-size: calc(var(--u) * 2.7); transform: translateZ(calc(var(--u) * 1.4)); }
        .bubble { position: relative; transform-style: preserve-3d; background: linear-gradient(165deg, var(--card-light), transparent 46%) var(--front); color: var(--card-text); border-radius: calc(var(--u) * 1.3); padding: calc(var(--u) * 1) calc(var(--u) * 1.3) calc(var(--u) * .9);
            box-shadow: inset 0 calc(var(--u) * .09) 0 var(--card-light), inset 0 calc(var(--u) * -.1) calc(var(--u) * .2) rgba(0, 0, 0, .18), calc(var(--u) * 0.055 * var(--lean)) calc(var(--u) * 0.075) 0 var(--depth), calc(var(--u) * 0.110 * var(--lean)) calc(var(--u) * 0.150) 0 var(--depth), calc(var(--u) * 0.165 * var(--lean)) calc(var(--u) * 0.225) 0 var(--depth), calc(var(--u) * 0.220 * var(--lean)) calc(var(--u) * 0.300) 0 var(--depth), calc(var(--u) * 0.275 * var(--lean)) calc(var(--u) * 0.375) 0 var(--depth), calc(var(--u) * 0.330 * var(--lean)) calc(var(--u) * 0.450) 0 var(--depth), calc(var(--u) * 0.385 * var(--lean)) calc(var(--u) * 0.525) 0 var(--depth), calc(var(--u) * 0.440 * var(--lean)) calc(var(--u) * 0.600) 0 var(--depth), calc(var(--u) * 0.495 * var(--lean)) calc(var(--u) * 0.675) 0 var(--depth), calc(var(--u) * 0.550 * var(--lean)) calc(var(--u) * 0.750) 0 var(--depth), calc(var(--u) * 0.605 * var(--lean)) calc(var(--u) * 0.825) 0 var(--depth), calc(var(--u) * 0.660 * var(--lean)) calc(var(--u) * 0.900) 0 var(--depth), calc(var(--u) * 0.715 * var(--lean)) calc(var(--u) * 0.975) 0 var(--depth), calc(var(--u) * .9 * var(--lean)) calc(var(--u) * 2.3) calc(var(--u) * 2) var(--card-shadow); }
        .tone-0 { --front: var(--card); --depth: var(--side); } .tone-1 { --front: var(--card-1); --depth: var(--side-1); } .tone-2 { --front: var(--card-2); --depth: var(--side-2); }
        .post .text { margin: 0; font-size: calc(var(--u) * 1.12); line-height: 1.45; font-weight: 500; display: -webkit-box; -webkit-line-clamp: 6; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; white-space: pre-line; }
        .post .who { display: flex; align-items: center; justify-content: space-between; gap: calc(var(--u) * .8); margin-top: calc(var(--u) * .55); }
        .post .person { display: flex; align-items: center; gap: calc(var(--u) * .6); min-width: 0; }
        .post .photo { flex: none; display: grid; place-items: center; width: calc(var(--u) * 2.3); height: calc(var(--u) * 2.3); border-radius: 50%; overflow: hidden; background: rgba(255, 255, 255, .9); color: #4F2763; font-size: calc(var(--u) * 1); font-weight: 700; box-shadow: 0 0 0 calc(var(--u) * .12) rgba(255, 255, 255, .75); }
        .post .photo img { display: block; width: 100%; height: 100%; object-fit: cover; }
        .post .name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--card-muted); font-size: calc(var(--u) * .92); font-weight: 500; }
        .post .stars { flex: none; font-size: calc(var(--u) * .95); }
        /* Faces and stars that rise from the foot, as in a live stream; behind the blocks and the QR code. */
        .stream { position: absolute; inset: 0; z-index: -1; overflow: hidden; pointer-events: none; }
        .stream > * { position: absolute; bottom: 0; opacity: 0; will-change: transform, opacity; }
        .stream .star { width: 1em; height: 1em; background: var(--star); -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M12 1.9l3 6.3 6.9.9-5.1 4.8 1.3 6.9L12 17.5l-6.1 3.3 1.3-6.9L2.1 9.1l6.9-.9z' stroke='%23000' stroke-width='1.6' stroke-linejoin='round'/%3E%3C/svg%3E") center / 100% 100% no-repeat; mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M12 1.9l3 6.3 6.9.9-5.1 4.8 1.3 6.9L12 17.5l-6.1 3.3 1.3-6.9L2.1 9.1l6.9-.9z' stroke='%23000' stroke-width='1.6' stroke-linejoin='round'/%3E%3C/svg%3E") center / 100% 100% no-repeat; }
        /* A new comment: a party popper in both lower corners, over everything but the QR code, for a few seconds. */
        .party { position: absolute; inset: 0; z-index: 3; overflow: hidden; pointer-events: none; }
        .party > * { position: absolute; left: 0; top: 0; will-change: transform, opacity; }
        .party .popper { font-size: calc(var(--u) * 7); line-height: 1; }
        .party .paper { width: calc(var(--u) * .95); height: calc(var(--u) * 1.45); border-radius: calc(var(--u) * .16); }
        .party .paper.dot { height: calc(var(--u) * .95); border-radius: 50%; }
        .party .paper.ribbon { width: calc(var(--u) * .45); height: calc(var(--u) * 2.9); border-radius: calc(var(--u) * .2); }
        /* The rating, the questions and the QR code: the same width, the same gap. */
        .side { grid-area: side; display: flex; flex-direction: column; justify-content: center; gap: calc(var(--u) * 1.6); width: calc(var(--u) * 15.8); }
        /* Some questions and their ratings; one after the other turns over to another question. --panel-solid: faces rise behind it. */
        .ask { flex: none; display: flex; flex-direction: column; justify-content: space-evenly; height: calc(var(--u) * (4.4 * var(--rows, 3) + .9)); padding: 0 calc(var(--u) * 1); border-radius: calc(var(--u) * 1.6); background: var(--panel-solid, var(--panel)); }
        .ask[hidden] { display: none; }
        .ask-row { display: flex; align-items: center; flex: none; gap: calc(var(--u) * .65); min-width: 0; }
        .ask-row .emoji { width: 1em; height: 1em; font-size: calc(var(--u) * 2); }
        .ask-words { min-width: 0; }
        .ask-title { font-size: calc(var(--u) * .92); line-height: 1.25; font-weight: 600; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; overflow-wrap: anywhere; }
        .ask-rating { display: flex; align-items: center; gap: calc(var(--u) * .4); margin-top: calc(var(--u) * .22); line-height: 1; white-space: nowrap; }
        .ask-rating .stars { flex: none; font-size: calc(var(--u) * .9); }
        .ask-rating .score { min-width: 1.5em; font-size: calc(var(--u) * 1.05); font-weight: 700; font-variant-numeric: tabular-nums; }
        .ask-rating .count { color: var(--muted); font-size: calc(var(--u) * .76); font-weight: 500; }
        aside { position: relative; z-index: 4; padding: calc(var(--u) * 1.25); border-radius: calc(var(--u) * 1.8); background: #fff; color: #1d1b20; text-align: center; box-shadow: 0 calc(var(--u) * .9) calc(var(--u) * 2.8) rgba(0, 0, 0, .22); }
        aside[hidden] { display: none; }
        aside .qr { position: relative; }
        aside .qr > * { width: 100% !important; height: auto !important; display: block; }
        aside .hint { margin-top: calc(var(--u) * .7); font-size: calc(var(--u) * 1.2); line-height: 1.2; font-weight: 700; letter-spacing: -.01em; }
        aside .link { margin-top: calc(var(--u) * .3); color: #6a6270; font-size: calc(var(--u) * .68); line-height: 1.35; overflow-wrap: anywhere; }
        footer { grid-area: foot; display: flex; justify-content: flex-end; align-items: center; min-height: calc(var(--u) * 2.4); color: var(--muted); font-size: calc(var(--u) * 1.2); }
        .empty { font-size: calc(var(--u) * 3); font-weight: 700; text-wrap: balance; }
        /* A screen that stands upright: the comments in two columns, the ratings and the QR code side by side below them. */
        @media (orientation: portrait) {
            :root { --u: min(1.7778vw, 1vh); }
            .screen { grid-template: "about about" auto "stage stage" minmax(0, 1fr) "rating qr" minmax(0, auto) "ask qr" minmax(0, auto) "foot foot" auto / minmax(0, 1fr) auto; gap: calc(var(--u) * 1.6); padding: calc(var(--u) * 3) calc(var(--u) * 3) calc(var(--u) * 1.3); }
            .side { display: contents; }
            .stage { margin: calc(var(--u) * 1.6) 0 calc(var(--u) * .6); }
            .rating { grid-area: rating; justify-content: flex-start; gap: calc(var(--u) * 1.2); padding-left: calc(var(--u) * 1.2); }
            .rating .emoji { font-size: calc(var(--u) * 4); }
            .rating .score { font-size: calc(var(--u) * 3.6); }
            .rating .stars { font-size: calc(var(--u) * 1.55); }
            .rating .count { font-size: calc(var(--u) * 1.1); }
            .ask { grid-area: ask; height: auto; min-height: calc(var(--u) * (3.5 * var(--rows, 3) + .9)); }
            .ask-row .emoji { font-size: calc(var(--u) * 2.3); }
            .ask-title { font-size: calc(var(--u) * 1.12); -webkit-line-clamp: 1; }
            .ask-rating .stars, .ask-rating .count { font-size: calc(var(--u) * .98); }
            .ask-rating .score { font-size: calc(var(--u) * 1.2); }
            aside { grid-area: qr; width: calc(var(--u) * 16.4); }
            h1 { font-size: calc(var(--u) * 2.7); -webkit-line-clamp: 3; }
            .flow { margin: 0 calc(var(--u) * -3); }
            .space { inset: 0 calc(var(--u) * 2.8); perspective: calc(var(--u) * 72); }
            /* No rating yet: the code alone, in the middle. */
            .screen:has(#rating[hidden]) aside { grid-column: 1 / -1; justify-self: center; }
        }
    </style>
</head>
<body>
<div class="screen">
    {{-- The app's own look (styles, a background, its logo): nothing here, an app may have its own. --}}
    @include('event::screen.look')
    <div class="stream" id="stream" aria-hidden="true"></div>
    <div class="party" id="party" aria-hidden="true"></div>
    <header class="about">
        @if ($event->coverUrl())
            <img class="cover" src="{{ $event->coverUrl() }}" alt="">
        @endif
        <div>
            <h1 id="message">{{ $settings['message'] ?: $event->title }}</h1>
            <div class="when" id="when">{{ $event->localStart()->format(\Iquesters\Foundation\Support\LocalTime::style('long')) }}</div>
            <div class="org" id="org">{{ $event->organisation?->name }}</div>
        </div>
    </header>
    <main class="stage" id="stage"></main>
    <div class="side">
        <div class="rating" id="rating" hidden>
            <span class="emoji" id="score-face" aria-hidden="true"></span>
            <div class="score" id="score"></div>
            <div>
                <span class="stars" id="score-stars" aria-hidden="true"></span>
                <div class="count" id="count"></div>
            </div>
        </div>
        <div class="ask" id="ask" hidden></div>
        <aside id="qr-box" hidden>
            <div class="qr" id="qr" aria-label="QR code to give feedback"></div>
            <div class="hint">Scan to give feedback</div>
            <div class="link" id="link"></div>
        </aside>
    </div>
    <footer>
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
    // Asks for what's new every 15 seconds and changes only that: nothing on the screen is drawn
    // again, so nothing jumps. A failed ask keeps the last data showing. Slides and the wall take turns.
    const DATA_URL = @json($dataUrl);
    const FACES = @json(\Iquesters\Event\Support\RatingStyle::FACES);
    const $ = (id) => document.getElementById(id);
    let data = null, scenes = [], shown = null, left = 0, qrFor = null, slidesFor = null, slides = [];

    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
    const set = (id, text) => { if ($(id).textContent !== text) $(id).textContent = text; };
    /** The screen stands upright. */
    const tall = matchMedia('(orientation: portrait)');
    /** --u in pixels. */
    const unit = () => tall.matches ? Math.min(innerWidth * .017778, innerHeight / 100) : Math.min(innerWidth / 100, innerHeight * .017778);

    /** The face of a rating; "turn" counts through its faces, so cards beside each other differ. */
    const face = (box, rating, turn = 0) => {
        const n = Math.min(5, Math.max(1, Math.round(rating))), faces = (window.ratingFaces || FACES)[n], one = faces[turn % faces.length];
        if (box.dataset.face === one) return box;
        box.dataset.face = one;
        if (window.ratingFaces) {
            const img = el('img'), round = el('span', 'round');
            img.alt = '';
            round.append(img);
            // Only when its picture is there; until then the face before it.
            img.onload = () => { if (box.dataset.face === one) { box.classList.add('ball'); box.replaceChildren(round); } };
            img.src = one;
        }
        else box.textContent = one;
        return box;
    };

    // ---- The live wall: three columns of comments (two on an upright screen) that float up, each at its own speed. One that left
    // at the top comes again at the foot once the others have been there; a new one comes in next.
    // Places and heights are in --u, so they stay right when the window changes.
    const wall = (() => {
        const GAP = 1.5, speeds = () => tall.matches ? [1.5, 1.15] : [1.5, 1.15, 1.35];
        const node = el('div', 'scene wall'), flow = el('div', 'flow'), space = el('div', 'space'), shownFaces = {}, cards = new Map();
        flow.append(space);
        node.append(el('div', 'wall-title', 'What people are saying'), flow);
        let before = null, started = false, edge = 0, speed = speeds(), columns = speed.map(() => []), latest = [];

        /** Always the same number from 0 to 1 for a comment: its width, its tilt and its colour. */
        const chance = (uid, n) => {
            let h = 2166136261 + n;
            for (const x of uid + n) h = Math.imul(h ^ x.charCodeAt(0), 16777619);
            h = Math.imul(h ^ (h >>> 15), 2246822507);

            return ((h ^ (h >>> 13)) >>> 0) / 4294967296;
        };
        const height = (column) => column.reduce((sum, c) => sum + c.h + GAP, -GAP);
        const room = () => flow.clientHeight / unit();
        /** The space between the cards of a column: more with few of them, so they go round without a hole. */
        const between = (column) => Math.max(GAP, (room() + 2 + Math.max(...column.map((c) => c.h)) - column.reduce((sum, c) => sum + c.h, 0)) / column.length);

        /** The person's picture; without one, or when it doesn't load, their initial. */
        function photo(p) {
            const box = el('span', 'photo', [...p.who.trim()][0]?.toUpperCase());
            box.setAttribute('aria-hidden', 'true');
            if (p.picture) {
                const img = el('img');
                img.referrerPolicy = 'no-referrer';
                img.alt = '';
                img.onload = () => box.replaceChildren(img);
                img.src = p.picture;
            }
            return box;
        }

        function card(p) {
            const column = columns.reduce((low, c, i) => (height(c) < height(columns[low]) ? i : low), 0), wide = 100 / speed.length, width = wide * (.86 + chance(p.uid, 1) * .08);
            const n = el('div', 'post tone-' + (column + columns[column].length) % 3), bubble = el('div', 'bubble');
            n.style.width = width + '%';
            n.style.left = column * wide + chance(p.uid, 3) * (wide - width) + '%';
            // The outer columns turned outwards, so the inner side of their blocks is seen.
            const turn = (2 * column / (speed.length - 1) - 1) * 10 + (chance(p.uid, 7) - .5) * 7;
            n.style.setProperty('--lean', (-turn / 9).toFixed(2));
            const level = Math.round(p.rating);
            if (p.rating) {
                const emoji = face(el('span', 'emoji'), p.rating, shownFaces[level] = (shownFaces[level] ?? -1) + 1), along = chance(p.uid, 8);
                // Each block the next of its four edges, somewhere along it: beside the words, never on them.
                const [x, y] = [[`${8 + along * 82}%`, 'calc(var(--u) * -.35)'], ['calc(100% + var(--u) * .7)', `${15 + along * 45}%`], [`${36 + along * 16}%`, 'calc(100% + var(--u) * .35)'], ['calc(var(--u) * -1)', `${12 + along * 40}%`]][edge++ % 4];
                emoji.style.setProperty('--x', x);
                emoji.style.setProperty('--y', y);
                bubble.append(emoji);
            }
            const who = el('div', 'who');
            const person = el('div', 'person');
            if (p.named) person.append(photo(p));
            person.append(el('span', 'name', p.who));
            who.append(person);
            if (p.rating) {
                const stars = el('span', 'stars');
                stars.style.setProperty('--r', p.rating);
                who.append(stars);
            }
            bubble.append(el('p', 'text', p.text), who);
            n.append(bubble);
            space.append(n);
            return { node: n, emoji: n.querySelector('.emoji'), column, y: 0, h: n.offsetHeight / unit(), tilt: (chance(p.uid, 4) - .5) * 2.4, near: chance(p.uid, 6) * 2, turn, beat: chance(p.uid, 5) * 6 };
        }

        function add(p) {
            const c = card(p), column = columns[c.column];
            cards.set(p.uid, c);
            if (!started) {
                const last = column[column.length - 1];
                c.y = last ? last.y + last.h + GAP : (c.column % 2) * 2.2;
                return column.push(c);
            }
            c.fresh = true;
            // Next to come in: before the ones that wait below.
            const at = column.findIndex((x) => x.y >= room()), place = at < 0 ? column.length : at, above = column[place - 1];
            c.y = Math.max(room() + .5, above ? above.y + above.h + GAP : 0);
            column.splice(place, 0, c);
            for (let i = place + 1; i < column.length; i++) column[i].y = Math.max(column[i].y, column[i - 1].y + column[i - 1].h + GAP);
        }

        function remove(uid, c) {
            cards.delete(uid);
            columns[c.column].splice(columns[c.column].indexOf(c), 1);
            c.node.classList.add('gone');
            setTimeout(() => c.node.remove(), 800);
        }

        function move(now) {
            requestAnimationFrame(move);
            // 30 times a second is smooth at this speed, and light enough to run all day.
            if (before !== null && now - before < 30) return;
            const passed = Math.min(.1, (now - (before ?? now)) / 1000), u = unit(), high = room();
            before = now;
            const all = columns.some((column) => height(column) > high * .8);
            columns.forEach((column, i) => {
                let y = Math.max(0, (high - height(column)) / 2);
                column.forEach((c) => {
                    // All of them fit: they stay, and only breathe a little.
                    if (all) c.y -= speed[i] * passed;
                    else { c.y += (y - c.y) * Math.min(1, passed * 2.5); y += c.h + GAP; }
                });
                while (all && column.length && column[0].y + column[0].h < -1) {
                    const first = column.shift(), last = column[column.length - 1];
                    first.y = Math.max(high + .5, last ? last.y + last.h + between([...column, first]) : 0);
                    column.push(first);
                }
                column.forEach((c) => {
                    if (c.fresh && c.y < high * .88) { c.fresh = false; if (shown === node) party(); }
                    // Waiting below or gone at the top: not drawn.
                    const seen = c.y < high + 2 && c.y + c.h > -2;
                    if (seen !== c.seen) { c.seen = seen; c.node.style.visibility = seen ? '' : 'hidden'; }
                    if (!seen) return;
                    const sway = Math.sin(now / 1900 + c.beat), up = c.y + (all ? 0 : sway * .3);
                    c.node.style.transform = `translate3d(0, ${up * u}px, ${c.near * u}px) rotateY(${c.turn + sway * 2.2}deg) rotateX(${7 + sway * 1.6}deg) rotateZ(${c.tilt}deg)`;
                    if (c.emoji) c.emoji.style.transform = `translateZ(${1.4 * u}px) rotate(${Math.sin(now / 1100 + c.beat) * 11}deg)`;
                });
            });
        }

        /** The heights once more: the letters' own font came later, or the window changed (full screen). */
        const measure = () => columns.forEach((column) => column.forEach((c, i) => {
            c.h = c.node.offsetHeight / unit();
            if (i) c.y = column[i - 1].y + column[i - 1].h + between(column);
        }));
        document.fonts?.ready.then(measure);
        addEventListener('resize', measure);
        // The screen was turned: the same comments in its number of columns.
        tall.addEventListener('change', () => {
            const was = started;
            space.replaceChildren();
            cards.clear();
            speed = speeds();
            columns = speed.map(() => []);
            started = false;
            latest.forEach(add);
            started = was;
            measure();
        });

        return {
            node,
            sync(posts) {
                latest = posts;
                const uids = new Set(posts.map((p) => p.uid));
                [...cards].forEach(([uid, c]) => uids.has(uid) || remove(uid, c));
                posts.forEach((p) => cards.has(p.uid) || add(p));
                if (!started && posts.length) { started = true; measure(); requestAnimationFrame(move); }
            },
            /** How many turns of a slide it stays. */
            turns: () => Math.max(2, Math.ceil(cards.size / 6)),
        };
    })();
    // ---- The happy faces of the comments' ratings and stars rise while the wall shows, some at a time from
    // different places; many at once when a new comment comes.
    const stream = (() => {
        const box = $('stream'), MOST = 26, HAPPY = 3.5, any = (list) => list[Math.floor(Math.random() * list.length)], between = (a, b) => a + Math.random() * (b - a);
        let ratings = [], on = false;

        /** From "left" (%), swinging at most "swing", so it is never cut off at an edge. */
        function rise(rating, { left, swing = 2.4, most = 3.2 }) {
            if (box.childElementCount >= MOST || document.hidden) return;
            const n = rating ? face(el('span', 'emoji'), rating, Math.floor(Math.random() * 9)) : el('span', 'star');
            const u = unit(), size = between(1.6, rating ? most : most * .8), drift = between(.4, 1) * swing * any([-1, 1]), high = between(.5, .82) * innerHeight, turn = between(-24, 24);
            n.style.left = left + '%';
            n.style.fontSize = `calc(var(--u) * ${size.toFixed(2)})`;
            box.append(n);
            const at = (x, y, scale, angle) => `translate3d(${x * u}px, ${-y}px, 0) scale(${scale}) rotate(${angle}deg)`;
            n.animate([
                { transform: at(0, -size * u, .5, 0), opacity: 0 },
                { transform: at(drift, high * .14, 1, turn), opacity: 1, offset: .14 },
                { transform: at(-drift, high * .45, 1, -turn), opacity: 1, offset: .45 },
                { transform: at(drift, high * .76, 1, turn), opacity: .9, offset: .76 },
                { transform: at(0, high, .8, 0), opacity: 0 },
            ], { duration: between(5200, 8200), easing: 'linear' }).onfinish = () => n.remove();
        }
        /** Mostly around the QR code, where there is room; not behind the name at the foot. */
        const place = () => any(tall.matches ? [{ left: between(5, 34) }, { left: between(62, 88) }] : [
            { left: between(76.2, 77), swing: .7, most: 2.2 }, { left: 96.9, swing: .4, most: 1.9 },
            { left: between(77, 92) }, { left: between(77, 92) }, { left: between(6, 38) }, { left: between(60, 70) },
        ]);

        setInterval(() => { if (on && shown === wall.node) rise(ratings.length && Math.random() < .6 ? any(ratings) : null, place()); }, 520);

        return {
            of(posts) { ratings = posts.map((p) => p.rating).filter((r) => r >= HAPPY); on = posts.length > 0; },
        };
    })();

    // ---- The party poppers: paper flies out of both lower corners to the middle and falls down.
    const party = (() => {
        const box = $('party'), COLOURS = ['#FFC93C', '#FF5A7A', '#4CD4A9', '#5AB8FF', '#FFFFFF', '#FF9F45', '#C58BFF'], between = (a, b) => a + Math.random() * (b - a);
        let last = -Infinity;

        function paper(right) {
            const n = el('span', 'paper ' + ['', '', 'dot', 'ribbon'][Math.floor(Math.random() * 4)]), u = unit();
            n.style.background = COLOURS[Math.floor(Math.random() * COLOURS.length)];
            box.append(n);
            // Thrown, slowed down by the air, pulled down.
            const way = right ? -1 : 1, from = [right ? innerWidth - 7 * u : 7 * u, innerHeight - 7 * u], angle = between(28, 82) * Math.PI / 180, speed = between(55, 150) * u;
            const spin = [between(-900, 900), between(-900, 900), between(-500, 500)], seconds = between(2.6, 4.2), frames = [];
            for (let f = 0; f <= 12; f++) {
                const t = f / 12 * seconds, air = (1 - Math.exp(-2.1 * t)) / 2.1;
                const x = from[0] + way * Math.cos(angle) * speed * air + Math.sin(t * 4 + spin[2]) * u, y = from[1] - Math.sin(angle) * speed * air + 7.5 * u * t * t;
                frames.push({ transform: `translate3d(${x}px, ${y}px, 0) rotateX(${spin[0] * t / seconds}deg) rotateY(${spin[1] * t / seconds}deg) rotateZ(${spin[2] * t / seconds}deg)`, opacity: f < 10 ? 1 : (12 - f) / 2 });
            }
            n.animate(frames, { duration: seconds * 1000, easing: 'linear' }).onfinish = () => n.remove();
        }

        function popper(right) {
            // The emoji opens to the upper right; the one on the right is mirrored.
            const n = el('span', 'popper', '🎉'), u = unit(), x = right ? innerWidth - 8.4 * u : 1.2 * u, y = innerHeight - 8.6 * u, at = (dx, dy, scale, turn) => `translate3d(${x + (right ? -dx : dx) * u}px, ${y + dy * u}px, 0) scale(${right ? -scale : scale}, ${scale}) rotate(${turn}deg)`;
            box.append(n);
            n.animate([
                { transform: at(-9, 9, .6, 30), opacity: 0 }, { transform: at(0, 0, 1, 0), opacity: 1, offset: .1 }, { transform: at(-.8, .8, .88, -6), opacity: 1, offset: .15 },
                { transform: at(.5, -.5, 1.18, 5), opacity: 1, offset: .19 }, { transform: at(0, 0, 1, 0), opacity: 1, offset: .26 }, { transform: at(0, 0, 1, 0), opacity: 1, offset: .82 }, { transform: at(-9, 9, .7, 20), opacity: 0 },
            ], { duration: 3200, easing: 'ease-out' }).onfinish = () => n.remove();
        }

        /** Several new comments at once: one blast. */
        return () => {
            if (performance.now() - last < 5000 || document.hidden) return;
            last = performance.now();
            [false, true].forEach((right) => { popper(right); setTimeout(() => { for (let i = 0; i < 75; i++) paper(right); }, 560); });
        };
    })();

    // ---- Above the QR code: three questions with their ratings. They come in one after the other, the stars
    // fill and the number counts up; every 3.5 seconds the next row turns over to a random other question.
    const ask = (() => {
        const box = $('ask'), ROWS = 3, TURN = 260, rows = [];
        let all = [], turn = 0;

        function row() {
            const node = el('div', 'ask-row'), words = el('div', 'ask-words'), line = el('div', 'ask-rating');
            const r = { node, face: el('span', 'emoji'), title: el('div', 'ask-title'), stars: el('span', 'stars'), score: el('span', 'score'), count: el('span', 'count'), q: null, run: 0 };
            r.face.setAttribute('aria-hidden', 'true');
            r.stars.setAttribute('aria-hidden', 'true');
            line.append(r.stars, r.score, r.count);
            words.append(r.title, line);
            node.append(r.face, words);
            box.append(node);
            return r;
        }
        /** The stars fill and the number counts, from "from" to the rating. */
        function grow(r, from) {
            const to = Number(r.q.average), run = ++r.run, start = performance.now();
            const step = (now) => {
                if (run !== r.run) return;
                const part = Math.min(1, Math.max(0, now - start) / 1000), at = from + (to - from) * (1 - (1 - part) ** 3);
                r.stars.style.setProperty('--r', at.toFixed(2));
                r.score.textContent = at.toFixed(1);
                if (part < 1) requestAnimationFrame(step);
            };
            step(start);
            r.face.animate([{ transform: 'scale(.4) rotate(-25deg)' }, { transform: 'scale(1.22) rotate(8deg)', offset: .6 }, { transform: 'none' }], { duration: 650, easing: 'ease-out' });
        }
        function fill(r, q, from = 0) {
            r.q = q;
            r.title.textContent = q.title;
            r.count.textContent = q.responses + (q.responses === 1 ? ' rating' : ' ratings');
            face(r.face, q.average);
            grow(r, from);
        }
        const turned = (angle) => ({ transform: `perspective(${45 * unit()}px) rotateX(${angle}deg)`, opacity: angle ? 0 : 1 });
        const comeIn = (r, delay = 0) => r.node.animate([turned(-90), turned(0)], { duration: TURN * 1.6, delay, easing: 'ease-out', fill: 'backwards' });

        setInterval(() => {
            if (!rows.length || document.hidden) return;
            const r = rows[turn++ % rows.length], others = all.filter((q) => !rows.some((x) => x.q.id === q.id));
            // All of them are there: the next one fills once more.
            if (!others.length) return grow(r, 0);
            const q = others[Math.floor(Math.random() * others.length)];
            r.node.animate([turned(0), turned(90)], { duration: TURN, easing: 'ease-in' }).onfinish = () => {
                if (!rows.includes(r)) return;
                const before = r.node.offsetHeight;
                fill(r, all.find((x) => x.id === q.id) || q);
                r.node.animate([{ height: before + 'px' }, { height: r.node.offsetHeight + 'px' }], { duration: TURN * 1.6, easing: 'ease-out' });
                comeIn(r);
            };
        }, 3500);

        return (questions) => {
            all = questions;
            box.hidden = !all.length;
            // A question that is gone, or more rows than questions.
            [...rows].forEach((r) => { if (!all.some((q) => q.id === r.q.id)) { rows.splice(rows.indexOf(r), 1); r.node.remove(); } });
            // New numbers count on from the ones that show.
            rows.forEach((r) => {
                const q = all.find((x) => x.id === r.q.id);
                if (q.average !== r.q.average || q.responses !== r.q.responses || q.title !== r.q.title) fill(r, q, Number(r.q.average));
            });
            const others = all.filter((q) => !rows.some((r) => r.q.id === q.id));
            for (let i = 0; rows.length < ROWS && others.length; i++) {
                const r = row(), [q] = others.splice(Math.floor(Math.random() * others.length), 1);
                rows.push(r);
                comeIn(r, i * 350);
                // Its words at once, so the rows have their places; the stars fill when it is there.
                fill(r, q);
                setTimeout(() => { if (rows.includes(r)) grow(r, 0); }, i * 350);
            }
            box.style.setProperty('--rows', rows.length);
        };
    })();

    const empty = el('div', 'scene');
    empty.append(el('div', 'empty'));

    function show(scene) {
        shown?.classList.remove('on');
        shown = scene;
        shown.classList.add('on');
        left = Math.max(5, data.seconds || 10) * (scene === wall.node ? wall.turns() : 1);
    }

    function render() {
        set('message', data.message || data.title);
        set('org', data.organisation || '');
        // Something else is the headline: the event's name stands with the date.
        set('when', [data.message && data.message !== data.title ? data.title : '', data.when].filter(Boolean).join(' · '));
        document.documentElement.dataset.theme = data.theme || 'dark';
        $('rating').hidden = !data.rating;
        if (data.rating) {
            set('score', Number(data.rating.average).toFixed(1));
            $('score-stars').style.setProperty('--r', data.rating.average);
            face($('score-face'), data.rating.average);
            set('count', data.rating.responses + (data.rating.responses === 1 ? ' rating' : ' ratings'));
        }
        ask(data.questions || []);
        $('qr-box').hidden = !data.feedback_url;
        if (data.feedback_url && qrFor !== data.feedback_url && window.QRCode) {
            $('qr').innerHTML = '';
            // An app may draw the code its own way (screen/look).
            if (window.drawQrCode) window.drawQrCode($('qr'), data.feedback_url);
            else new QRCode($('qr'), { text: data.feedback_url, width: 1024, height: 1024, colorDark: '#1D1B20', correctLevel: QRCode.CorrectLevel.M });
            $('link').textContent = data.feedback_url.replace(/^https?:\/\//, '');
            qrFor = data.feedback_url;
        }

        const wanted = JSON.stringify(data.slides || []);
        if (wanted !== slidesFor) {
            slidesFor = wanted;
            slides = (data.slides || []).map((s) => {
                const node = el('div', 'scene slide');
                node.append(el('h2', null, s.title));
                if (s.text) node.append(el('p', null, s.text));
                return node;
            });
        }
        empty.firstChild.textContent = data.feedback_url ? 'Scan the code and tell us how it was.' : 'Welcome!';
        const posts = data.wall || [];
        scenes = [...slides, ...(posts.length ? [wall.node] : [])];
        if (!scenes.length) scenes = [empty];
        const stage = $('stage');
        [...stage.children].forEach((n) => scenes.includes(n) || n.remove());
        scenes.forEach((n) => n.parentNode === stage || stage.append(n));
        wall.sync(posts);
        stream.of(posts);
        if (!scenes.includes(shown)) show(scenes[0]);
    }

    async function load() {
        try {
            const res = await fetch(DATA_URL, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (res.status === 404) { $('status').textContent = 'This screen is off.'; return; }
            const body = await res.json();
            data = body.data;
            render();
            $('status').textContent = '';
        } catch (e) {
            $('status').innerHTML = '<span class="offline">Reconnecting…</span>';
        }
    }

    load();
    setInterval(load, 15000);
    setInterval(() => {
        if (scenes.length > 1 && --left <= 0) show(scenes[(scenes.indexOf(shown) + 1) % scenes.length]);
    }, 1000);
})();
</script>
</body>
</html>
