@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Food', $event->title]))

@section('content')
{{--
    The food counter, made for a phone. A pass is scanned (or its code typed): saved at once, and
    the page shows who it is and what is left. "Food given" saves what was handed out; Undo takes
    it back. All through foundation's API (MealScanRules, MealServingRules).
--}}
<div class="d-grid gap-3 mx-auto" style="grid-template-columns: minmax(0, 1fr); max-width: 560px;"
     id="food"
     data-scan="{{ url('/api/foundation/v1/entity/store/event_meal_servings').'?event='.$event->uid }}"
     data-given="{{ url('/api/foundation/v1/business-entity/update/event-meal-serving') }}"
     data-undo="{{ url('/api/foundation/v1/entity/update/event_meal_servings') }}"
     data-totals="{{ route('events.crew.food.data', $event->uid) }}">

    <a href="{{ route('events.crew.show', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Crew</a>

    <div>
        <h1 class="fs-5 mb-0">Food</h1>
        <div class="small text-muted">{{ $event->title }}</div>
    </div>

    {{-- Given and booked, by kind. --}}
    <div class="d-flex flex-wrap gap-2" data-food="totals"></div>

    @include('event::partials.scanner')

    {{-- The pass scanned last: what is left of it, or why not, or what was given. --}}
    <div class="card border-0 shadow-sm" data-food="pass" hidden>
        <div class="card-body d-grid gap-3">
            <div>
                <div class="fs-5 fw-semibold" data-food="name"></div>
                <div class="small text-muted" data-food="people"></div>
                <div class="small text-warning-emphasis" data-food="note"></div>
            </div>
            <div class="d-grid gap-2" data-food="kinds"></div>
            <button type="button" class="btn btn-success btn-lg" data-food="give">Food given</button>
        </div>
    </div>
    <div class="alert mb-0" role="status" aria-live="polite" data-food="result" hidden>
        <div class="fw-semibold" data-food="who"></div>
        <div data-food="message"></div>
        <button type="button" class="btn btn-sm btn-link px-0" data-food="undo" hidden>Undo</button>
    </div>
</div>

<script>
window.addEventListener('load', () => {
    const root = document.getElementById('food');
    const $ = (k) => root.querySelector('[data-food="' + k + '"]');
    const OFFLINE = 'Could not reach the server. Try again.';
    // The scan on the page (its uid, the kinds left, how many of each will be given), and the one Undo is for.
    let pass = null, given = null, busy = false;

    const el = (tag, cls, text) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined) node.textContent = text;
        return node;
    };

    async function ask(url, method = 'GET', data = null) {
        try {
            const res = await fetch(url, {
                method, credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(data ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' } : {}) },
                body: data ? JSON.stringify(data) : undefined,
            });
            const body = await res.json().catch(() => ({}));
            return { ok: res.ok, message: window.uiSessionEndedMessage?.(res.status) || body.message || OFFLINE, data: body.response_schema?.data ?? null, errors: body.response_schema?.errors || {} };
        } catch (e) {
            return { ok: false, message: OFFLINE, data: null, errors: {} };
        }
    }

    function drawTotals(totals) {
        $('totals').replaceChildren(...(totals || []).map((t) => el('span', 'badge text-bg-light border fw-normal fs-6', t.label + ' ' + t.given + ' of ' + t.booked)));
    }

    const people = (n) => n + (n === 1 ? ' person' : ' people');

    function say(message, tone, who = '', undo = null) {
        given = undo;
        $('result').hidden = !message;
        $('result').className = 'alert mb-0 alert-' + tone;
        $('who').textContent = who;
        $('message').textContent = message;
        $('undo').hidden = !undo;
    }

    /** What is left of the pass: as many as there are, changed with − and +. */
    function drawPass() {
        $('pass').hidden = !pass;
        if (!pass) return;
        const chosen = pass.kinds.reduce((sum, k) => sum + k.n, 0);
        $('name').textContent = pass.name || '';
        $('people').textContent = people(pass.people);
        $('note').textContent = pass.note || '';
        $('kinds').replaceChildren(...pass.kinds.map((k) => {
            const row = el('div', 'd-flex align-items-center gap-2');
            const step = (sign, by, off, word) => {
                const b = el('button', 'btn btn-outline-secondary btn-lg', sign);
                b.type = 'button';
                b.disabled = busy || off;
                b.setAttribute('aria-label', word + ' ' + k.label);
                b.addEventListener('click', () => { k.n += by; drawPass(); });
                return b;
            };
            row.append(el('span', 'flex-grow-1 fs-5', k.label), step('−', -1, k.n === 0, 'One less'),
                el('span', 'fs-4 fw-semibold text-center', String(k.n)), step('+', 1, k.n >= k.left || chosen >= pass.left, 'One more'));
            row.children[2].style.minWidth = '2.5rem';
            return row;
        }));
        $('give').disabled = busy || chosen === 0;
    }

    const scanner = passScanner(async (code) => {
        const answer = await ask(root.dataset.scan, 'POST', { code });
        if (answer.ok) {
            pass = answer.data;
            let left = pass.left;
            pass.kinds.forEach((k) => { k.n = Math.min(k.left, left); left -= k.n; });
            say('', 'success');
            drawTotals(pass.totals);
        } else {
            pass = null;
            const e = answer.errors;
            say(answer.message, 'danger', e.name ? e.name + ', ' + people(e.people) : '');
        }
        drawPass();
        if (navigator.vibrate) navigator.vibrate(answer.ok ? 80 : [60, 60, 60]);
    }, { oncePerPass: true });

    $('give').addEventListener('click', async () => {
        if (busy || !pass) return;
        busy = true;
        drawPass();
        const answer = await ask(root.dataset.given + '/' + pass.uid, 'PUT', { meals: Object.fromEntries(pass.kinds.map((k) => [k.meal, k.n])) });
        busy = false;
        if (answer.ok) {
            pass = null;
            say(answer.message, 'success', '', answer.data.uid);
            drawTotals(answer.data.totals);
        } else {
            say(answer.message, 'danger');
        }
        drawPass();
    });

    $('undo').addEventListener('click', async () => {
        if (busy || !given) return;
        busy = true;
        const answer = await ask(root.dataset.undo + '/' + given, 'PUT', { undo: true });
        busy = false;
        say(answer.message, answer.ok ? 'secondary' : 'danger');
        if (answer.ok) drawTotals(answer.data.totals);
        scanner.forget();
    });

    // What other counters give meanwhile.
    drawTotals(@json($totals));
    setInterval(async () => {
        if (document.hidden || busy) return;
        const answer = await ask(root.dataset.totals);
        if (answer.ok) drawTotals(answer.data);
    }, 30000);
});
</script>
@endsection
