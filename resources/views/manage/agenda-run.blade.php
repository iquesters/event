@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Run the agenda', $event->title]))

@section('content')
{{--
    Run the agenda, on the day, made for a phone: the day's sessions, one group for each room, the
    current one first. A press goes to the business entity event-agenda (AgendaRun); its answer is
    the agenda now, drawn again here. Reschedule, Cancel and New link are form schemas.
    Times are shown in the organiser's own zone, as on every page.
--}}
@php
    $T = \Iquesters\Foundation\Support\LocalTime::class;
    $F = \Iquesters\Event\Support\ScheduleForms::class;
@endphp
<div class="d-grid gap-3 mx-auto" style="grid-template-columns: minmax(0, 1fr); max-width: 640px;"
     id="agenda-run"
     data-event="{{ $event->uid }}"
     data-url="{{ route('events.manage.agenda.data', $event->uid) }}"
     data-save="{{ url('/api/foundation/v1/business-entity/update/event-agenda/'.$event->uid) }}"
     data-zone="{{ $T::zone() }}"
     data-clock="{{ $T::clock() }}">

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        @if ($manages)
            <a href="{{ route('events.manage.schedule', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Days and sessions</a>
        @else
            <a href="{{ route('events.crew.show', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Crew</a>
        @endif
        @if ($event->status !== 'draft')
            <div class="d-flex flex-wrap gap-2">
                <a href="{{ \Iquesters\Event\Support\AgendaLinkRules::url($event) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-tv"></i> Agenda screen</a>
                @if ($manages)
                    <a href="#new-link" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="new-link">New link</a>
                @endif
            </div>
        @endif
    </div>
    @if ($manages && $event->status !== 'draft')
        <div class="collapse" id="new-link">
            <div class="card border-0 shadow-sm"><div class="card-body d-grid gap-2">
                <div class="small">The agenda screen gets a new link. The old one stops working.</div>
                @include('userinterface::components.form', ['id' => $F::NEW_LINK, 'entity_uid' => $event->uid, 'formData' => ''])
            </div></div>
        </div>
    @endif

    <div>
        <h1 class="fs-5 mb-0">Run the agenda</h1>
        <div class="small text-muted">{{ $event->title }}</div>
    </div>

    <ul class="nav nav-pills small gap-1" data-ar="days" hidden></ul>
    <div class="alert small mb-0" role="status" aria-live="polite" data-ar="message" hidden></div>
    <div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);" data-ar="rooms"></div>
</div>

{{-- One window: the choice (move the later sessions, or keep their times), Reschedule, Cancel. --}}
<div class="modal fade" id="agenda-window" tabindex="-1" aria-labelledby="agenda-window-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6" id="agenda-window-title"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="agenda-window-body"></div>
        </div>
    </div>
</div>

<style>
    #agenda-run .ar-session { border-top: 1px solid var(--bs-border-color); padding: .75rem 0; }
    #agenda-run .ar-session:first-child { border-top: 0; }
    #agenda-run .ar-head { display: block; width: 100%; padding: 0; border: 0; background: none; color: inherit; text-align: left; }
    #agenda-run .ar-now { border-left: .25rem solid var(--bs-success); padding-left: .75rem; }
    #agenda-run .ar-buttons .btn { min-height: 2.75rem; }
    #agenda-run .ar-minutes { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .5rem; }
</style>

<script>
window.addEventListener('load', () => {
    const root = document.getElementById('agenda-run');
    const $ = (k) => root.querySelector('[data-ar="' + k + '"]');
    const windowEl = document.getElementById('agenda-window');
    const win = bootstrap.Modal.getOrCreateInstance(windowEl);
    const EVENT = root.dataset.event;
    const RESCHEDULE = @json($F::RESCHEDULE), CANCEL = @json($F::CANCEL);
    const OFFLINE = 'Could not reach the server. Try again.';
    let agenda = @json($agenda);
    let busy = false, touching = false;
    // Sessions opened or closed by hand (uid => open); the others: the current one and the next are open.
    const opened = new Map();

    const el = (tag, cls, text) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    };
    const icon = (name) => el('i', 'fas fa-fw ' + name);

    // ---- Times, in the organiser's own zone and clock ----

    const parts = (iso) => {
        const out = {};
        new Intl.DateTimeFormat('en-US', { timeZone: root.dataset.zone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
            .formatToParts(new Date(iso)).forEach((p) => { out[p.type] = p.value; });
        return out;
    };
    const time = (iso) => {
        const p = parts(iso), hour = parseInt(p.hour, 10);
        return root.dataset.clock === '24' ? p.hour + ':' + p.minute : ((hour % 12) || 12) + ':' + p.minute + ' ' + (hour < 12 ? 'AM' : 'PM');
    };
    const typed = (iso) => {
        if (!iso) return '';
        const p = parts(iso);
        return p.year + '-' + p.month + '-' + p.day + 'T' + p.hour + ':' + p.minute;
    };
    /** "11:40 AM (was 11:30 AM) – 12:10 PM" */
    const times = (s) => {
        const was = (old) => (old ? ' (was ' + time(old) + ')' : '');
        const end = s.ends_at ? ' – ' + time(s.ends_at) : '';
        return time(s.starts_at) + was(s.planned_starts_at) + end + (s.planned_starts_at ? '' : was(s.planned_ends_at));
    };

    // ---- Drawing ----

    function say(text, tone = 'warning') {
        const box = $('message');
        box.hidden = !text;
        box.className = 'alert small mb-0 alert-' + tone;
        box.textContent = text || '';
    }

    function button(label, cls, press) {
        const b = el('button', 'btn ' + cls, label);
        b.type = 'button';
        b.disabled = busy;
        b.addEventListener('click', press);
        return b;
    }

    function sessionBox(room, s, openByItself) {
        const box = el('div', 'ar-session' + (s.state === 'now' ? ' ar-now' : ''));
        const open = opened.has(s.uid) ? opened.get(s.uid) : openByItself;
        const has = (name) => s.buttons.includes(name);

        const head = el(s.buttons.length ? 'button' : 'div', 'ar-head');
        const top = el('div', 'd-flex flex-wrap align-items-center gap-2');
        top.append(el('span', 'small text-muted', times(s)));
        if (s.state === 'now') top.append(el('span', 'badge text-bg-success', 'Now'));
        if (s.state === 'over') top.append(el('span', 'badge text-bg-secondary', 'Over'));
        if (s.state === 'cancelled') top.append(el('span', 'badge text-bg-danger', 'Cancelled'));
        if (s.over_by) top.append(el('span', 'badge text-bg-warning', 'Over by ' + s.over_by + ' min'));
        if (s.is_fixed) top.append(el('span', 'badge text-bg-light border', 'Fixed time'));
        if (s.buttons.length) {
            const chevron = icon(open ? 'fa-chevron-up' : 'fa-chevron-down');
            chevron.classList.add('ms-auto', 'text-muted');
            top.append(chevron);
            head.type = 'button';
            head.setAttribute('aria-expanded', String(open));
            head.addEventListener('click', () => { opened.set(s.uid, !open); draw(); });
        }
        head.append(top, el('div', 'fw-semibold' + (s.state === 'over' || s.state === 'cancelled' ? ' text-muted' : ''), s.title));
        const about = [s.speakers.join(', '), s.reserved ? s.reserved + (s.reserved === 1 ? ' seat reserved' : ' seats reserved') : ''].filter(Boolean);
        if (about.length) head.append(el('div', 'small text-muted', about.join(' · ')));
        box.append(head);
        if (!open || !s.buttons.length) return box;

        const buttons = el('div', 'ar-buttons d-grid gap-2 mt-2');
        const main = el('div', 'd-flex gap-2');
        const press = (action, more = {}) => () => save({ session: s.uid, action, token: room.token, ...more });
        if (has('start')) main.append(button('Start', 'btn-primary flex-fill', press('start')));
        if (has('end')) main.append(button('End', (has('start_next') ? 'btn-outline-primary' : 'btn-primary') + ' flex-fill', press('end')));
        if (has('start_next')) main.append(button('Start next', 'btn-primary flex-fill', press('start_next')));
        if (main.children.length) buttons.append(main);
        if (has('time')) {
            const minutes = el('div', 'ar-minutes');
            [5, 10, 15, -5, -10, -15].forEach((n) => minutes.append(
                button((n > 0 ? '+' : '−') + Math.abs(n) + ' min', 'btn-outline-secondary', press('time', { minutes: n }))));
            buttons.append(minutes);
        }
        const other = el('div', 'd-flex gap-2');
        if (has('reschedule')) {
            other.append(button('Reschedule', 'btn-outline-secondary flex-fill', () => form(RESCHEDULE, 'Reschedule: ' + s.title, room, s,
                { starts_at: typed(s.starts_at), ends_at: typed(s.ends_at), room: s.room || '' })));
        }
        if (has('cancel')) other.append(button('Cancel', 'btn-outline-danger flex-fill', () => form(CANCEL, 'Cancel: ' + s.title, room, s, {})));
        if (other.children.length) buttons.append(other);
        box.append(buttons);

        return box;
    }

    function roomBox(room, alone) {
        const card = el('section', 'card border-0 shadow-sm');
        const body = el('div', 'card-body');
        const head = el('div', 'd-flex flex-wrap justify-content-between align-items-center gap-2 mb-2');
        if (room.name || !alone) head.append(el('h2', 'fs-6 mb-0', room.name || 'No room'));
        if (room.undo) {
            const undo = button('Undo: ' + room.undo.label, 'btn-sm btn-outline-secondary', () => save({ action: 'undo', uid: room.undo.uid, token: room.token }));
            undo.prepend(icon('fa-rotate-left'), ' ');
            head.append(undo);
        }
        if (head.children.length) body.append(head);
        const list = el('div');
        // The current one first, the others in time order.
        const current = room.sessions.filter((s) => s.state === 'now');
        const next = room.sessions.find((s) => s.state === 'planned' || s.state === 'soon');
        [...current, ...room.sessions.filter((s) => s.state !== 'now')]
            .forEach((s) => list.append(sessionBox(room, s, s.state === 'now' || s === next)));
        body.append(list);
        card.append(body);
        return card;
    }

    function draw() {
        const days = $('days');
        days.hidden = agenda.days.length < 2;
        days.replaceChildren(...agenda.days.map((d) => {
            const item = el('li', 'nav-item');
            const b = el('button', 'nav-link py-1 px-2' + (agenda.day && d.uid === agenda.day.uid ? ' active' : ''), d.label);
            b.type = 'button';
            b.addEventListener('click', () => { say(''); load(d.uid); });
            item.append(b);
            return item;
        }));
        $('rooms').replaceChildren(...(agenda.rooms.length
            ? agenda.rooms.map((room) => roomBox(room, agenda.rooms.length === 1))
            : [el('div', 'small text-muted', 'No sessions on this day yet.')]));
    }

    function show(now) {
        agenda = now;
        draw();
    }

    // ---- Asking and saving ----

    async function ask(url, options = {}) {
        const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(options.headers || {}) } });
        const body = await res.json().catch(() => ({}));
        return { ok: res.ok, message: window.uiSessionEndedMessage?.(res.status) || body.message || OFFLINE, data: body.response_schema?.data ?? null, errors: body.response_schema?.errors || {} };
    }

    async function load(day = agenda.day?.uid) {
        try {
            const answer = await ask(root.dataset.url + (day ? '?day=' + encodeURIComponent(day) : ''));
            if (answer.ok) show(answer.data);
            else say(answer.message, 'danger');
        } catch (e) {
            say(OFFLINE, 'danger');
        }
    }

    /** One press. The later sessions: the organiser is asked, and the same press goes again with the choice. */
    async function save(press, tries = 0) {
        if (busy && !tries) return;
        busy = true;
        if (!tries) { say(''); draw(); }
        let answer;
        try {
            answer = await ask(root.dataset.save, {
                method: 'PUT', body: JSON.stringify(press),
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            });
        } catch (e) {
            answer = { ok: false, message: OFFLINE, errors: {} };
        }
        // Undo: the press isn't in the history yet (a queued job writes it).
        if (answer.errors.code === 'wait' && tries < 15) {
            setTimeout(() => save(press, tries + 1), 1000);
            return;
        }
        busy = false;
        result(answer, press);
    }

    function result(answer, press) {
        if (answer.ok) {
            show(answer.data);
            say((answer.data.warnings || []).join(' '));
            return;
        }
        if (answer.errors.code === 'choose') {
            draw();
            choose(answer, press);
            return;
        }
        if (answer.errors.agenda) show(answer.errors.agenda);
        else draw();
        say(answer.message, answer.errors.code === 'changed' ? 'warning' : 'danger');
    }

    function choose(answer, press) {
        const { move, keep } = answer.errors;
        const option = (label, later, what) => {
            const box = el('div', 'border rounded p-3 d-grid gap-2');
            what.sessions?.forEach((s) => box.append(el('div', 'small', s.title + ': ' + s.from + ' → ' + s.to)));
            what.warnings?.forEach((w) => box.append(el('div', 'small text-warning-emphasis', w)));
            if (what.refused) box.append(el('div', 'small text-danger', what.refused));
            const b = button(label, later === 'move' ? 'btn-primary' : 'btn-outline-primary', () => { win.hide(); save({ ...press, later }); });
            b.disabled = Boolean(what.refused);
            box.prepend(b);
            return box;
        };
        const body = el('div', 'd-grid gap-3');
        body.append(option('Move the later sessions', 'move', move || {}), option('Keep the later times', 'keep', keep || {}));
        openWindow(answer.message, body);
    }

    function openWindow(title, body) {
        document.getElementById('agenda-window-title').textContent = title;
        document.getElementById('agenda-window-body').replaceChildren(body);
        win.show();
    }

    /** Reschedule or Cancel: the form schema, filled in for this session. */
    function form(slug, title, room, s, values) {
        const f = document.createElement('form');
        f.id = slug;
        f.method = 'POST';
        f.className = 'lab-form';
        f.dataset.entityUid = EVENT;
        f.dataset.formData = JSON.stringify({ session: s.uid, token: room.token, ...values });
        openWindow(title, f);
        setupForm(f);
    }

    // The form's answer is the agenda now, as for a button.
    const ours = (e) => e.detail && [RESCHEDULE, CANCEL].includes(e.detail.formId);
    window.addEventListener('lab-form:submitted', (e) => {
        if (!ours(e)) return;
        e.preventDefault();
        win.hide();
        result({ ok: true, data: e.detail.response?.data ?? e.detail.response?.response_schema?.data }, e.detail.payload);
    });
    window.addEventListener('lab-form:submit-failed', (e) => {
        const errors = e.detail?.errors || {};
        // Something typed is wrong: the form says so under the field.
        if (!ours(e) || !errors.code) return;
        win.hide();
        result({ ok: false, message: e.detail.message, errors }, e.detail.payload);
    });

    // Another organiser's presses, and "Over by": asked for every 15 seconds while the page is in view.
    const idle = () => !document.hidden && !busy && !touching && !windowEl.classList.contains('show');
    root.addEventListener('pointerdown', () => { touching = true; });
    ['pointerup', 'pointercancel'].forEach((name) => window.addEventListener(name, () => setTimeout(() => { touching = false; }, 300)));
    const refresh = async () => {
        if (!idle()) return;
        try {
            const answer = await ask(root.dataset.url + (agenda.day ? '?day=' + encodeURIComponent(agenda.day.uid) : ''));
            if (answer.ok && idle()) show(answer.data);
        } catch (e) { /* the agenda stays as it was; the next one may work */ }
    };
    setInterval(refresh, 15000);
    document.addEventListener('visibilitychange', refresh);

    draw();
    say((agenda.warnings || []).join(' '));
});
</script>
@endsection
