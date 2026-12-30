{{--
    Everyone on the pass that was read, a row for each: those still to come have a slide (it saves
    only when it is pulled to its end, never on a tap), below them who is done, with the time.
    Check-in and the food counter; the page starts it after including this:

        const list = passPeople({
            label: 'Check In',                      // on the slide
            save: (row, pass) => ask(…),            // {ok, data: the pass as it is now, message, errors}
            undo: (row, pass) => ask(…),            // only for the event's admins
            saved: (pass) => …,                     // the numbers on the page
            told: (row) => 'Asha Rao is checked in. Welcome!',   // in the snackbar, once the slide is saved
            already: 'checked in',                  // in the snackbar, when nobody on the pass is left
        });
        list.finding(); list.show(pass); list.say('No pass with …', 'danger'); list.busy();
--}}
<style>
    /* Scrolled into view after a scan: clear of the bar at the top and the menu at the bottom of a phone. */
    #pass-people, #pass-message, #pass-finding { scroll-margin: 72px 0 88px; }
    #pass-finding[hidden] { display: none !important; }
    .pass-slide { --knob: 44px; position: relative; flex: none; width: 152px; height: var(--knob); border-radius: var(--knob); overflow: hidden; background: rgba(var(--bs-primary-rgb), .12); color: var(--bs-primary); user-select: none; -webkit-user-select: none; }
    .pass-slide:focus-visible { outline: 2px solid var(--bs-primary); outline-offset: 2px; }
    .pass-slide-label { position: absolute; inset: 0 0 0 var(--knob); display: flex; align-items: center; justify-content: center; font-size: .9rem; font-weight: 600; white-space: nowrap; }
    .pass-slide-knob { position: absolute; inset: 0 auto 0 0; width: var(--knob); border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--bs-primary); color: #fff; cursor: grab; touch-action: none; box-shadow: -200px 0 0 178px var(--bs-primary); }
    .pass-slide.is-back .pass-slide-knob { transition: transform .2s; }
    .pass-slide.is-off { opacity: .5; pointer-events: none; }
    .food-mark { display: inline-block; flex: none; width: 14px; height: 14px; border: 1.5px solid; border-radius: 2px; background: radial-gradient(currentColor 0 3px, transparent 3.5px); }
    .food-mark-veg { color: var(--bs-success); }
    .food-mark-non_veg { color: var(--bs-danger); }
</style>

<div class="card border-0 shadow-sm" id="pass-people" hidden>
    <div class="card-body py-2">
        <div class="d-flex justify-content-between align-items-baseline gap-3 py-1">
            <div class="fs-5 fw-semibold text-break" data-pass="title"></div>
            <div class="fs-5 text-muted text-nowrap" data-pass="code"></div>
        </div>
        <div class="small text-warning-emphasis pb-1" data-pass="note"></div>
        <div data-pass="rows"></div>
    </div>
</div>
<div class="d-flex justify-content-center align-items-center gap-2 py-4 text-primary fs-5" id="pass-finding" role="status" hidden>
    <span class="spinner-border" aria-hidden="true"></span> {{ \Iquesters\Event\Support\EventWords::t('Finding ticket…') }}
</div>
<div class="alert mb-0" id="pass-message" role="status" aria-live="polite" hidden></div>

<script>
window.passAsk = async (url, method = 'GET', data = null) => {
    const offline = 'Could not reach the server. Try again.';
    try {
        const res = await fetch(url, {
            method, credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(data ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' } : {}) },
            body: data ? JSON.stringify(data) : undefined,
        });
        const body = await res.json().catch(() => ({}));
        const message = window.uiSessionEndedMessage?.(res.status) || (res.status === 429 ? 'Too many tries. Wait a moment.' : body.message) || offline;
        return { ok: res.ok, message, data: body.response_schema?.data ?? null, errors: body.response_schema?.errors || {} };
    } catch (e) {
        return { ok: false, message: offline, data: null, errors: {} };
    }
};

window.passPeople = ({ label, save, undo = null, saved = () => {}, told, already }) => {
    const card = document.getElementById('pass-people');
    const note = document.getElementById('pass-message');
    const finding = document.getElementById('pass-finding');
    const $ = (k) => card.querySelector('[data-pass="' + k + '"]');
    let pass = null, saving = false, pulling = false;

    const el = (tag, cls, ...inside) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        node.append(...inside.filter((x) => x !== null && x !== ''));
        return node;
    };

    function say(message, tone = 'danger') {
        note.hidden = !message;
        note.className = 'alert mb-0 alert-' + tone;
        note.textContent = message || '';
    }

    const word = @json(\Iquesters\Event\Support\EventWords::t('Ticket'));
    const code = () => pass.short_code.replace(/^(.{3})/, '$1 ');
    /** Shoz's own snackbar, one at a time so that they don't cover the rows. */
    const confirmed = (message) => window.showSnackbar?.(message, 'success', { stackMode: 'replace' });

    /** One save at a time; then the pass as the server has it. */
    async function run(how, row) {
        if (saving) return;
        saving = true;
        say('');
        card.querySelectorAll('.pass-slide').forEach((s) => s.classList.add('is-off'));
        const answer = await how(row, pass);
        saving = false;
        const now = answer.ok ? answer.data : (answer.errors.people ? answer.errors : null);
        if (now) pass = { ...now, uid: now.uid || pass.uid };
        draw();
        if (now) saved(pass);
        if (!answer.ok) say(answer.message);
        else if (how === save) confirmed(told(row));
        if (navigator.vibrate) navigator.vibrate(answer.ok ? 80 : [60, 60, 60]);
    }

    /** The knob is pulled from left to right (or the right arrow key); let go before the end, it goes back. */
    function slide(row, who) {
        const knob = el('span', 'pass-slide-knob', el('i', 'fas fa-angles-right'));
        const track = el('div', 'pass-slide', el('span', 'pass-slide-label', label), knob);
        track.tabIndex = 0;
        track.setAttribute('role', 'slider');
        track.setAttribute('aria-label', label + ': ' + who);
        track.setAttribute('aria-valuemin', 0);
        track.setAttribute('aria-valuemax', 100);
        let from = null, at = 0;
        const end = () => track.clientWidth - knob.offsetWidth;
        const move = (x) => {
            at = Math.max(0, Math.min(end(), x));
            knob.style.transform = 'translateX(' + at + 'px)';
            track.setAttribute('aria-valuenow', Math.round(at / end() * 100));
        };
        const back = () => { track.classList.add('is-back'); move(0); };
        const finish = () => {
            move(end());
            knob.replaceChildren(el('i', 'fas fa-circle-notch fa-spin'));
            run(save, row);
        };
        track.setAttribute('aria-valuenow', 0);
        knob.addEventListener('pointerdown', (e) => {
            if (saving || pulling || (e.pointerType === 'mouse' && e.button !== 0)) return;
            pulling = true;
            from = e.clientX;
            track.classList.remove('is-back');
            knob.setPointerCapture(e.pointerId);
        });
        knob.addEventListener('pointermove', (e) => { if (from !== null) move(e.clientX - from); });
        const letGo = (done) => {
            if (from === null) return;
            from = null;
            pulling = false;
            done && at >= end() * 0.9 ? finish() : back();
        };
        knob.addEventListener('pointerup', () => letGo(true));
        knob.addEventListener('pointercancel', () => letGo(false));
        track.addEventListener('keydown', (e) => {
            if (saving || !['ArrowRight', 'ArrowLeft'].includes(e.key)) return;
            e.preventDefault();
            track.classList.add('is-back');
            move(at + (e.key === 'ArrowRight' ? 1 : -1) * end() / 4);
            if (at >= end()) finish();
        });
        track.addEventListener('blur', () => { if (!saving && from === null) back(); });
        return track;
    }

    function drawRow(row) {
        const meal = row.meal ? [row.meal.mark ? el('span', 'food-mark food-mark-' + row.meal.mark) : null, el('span', '', row.meal.label)] : [];
        const main = el('div', 'fs-5 text-break lh-sm d-flex align-items-center gap-2' + (row.done || row.none ? ' text-muted' : ''), ...(row.name ? [row.name] : meal));
        const under = row.name ? [...meal, row.detail ? el('span', '', row.detail) : null] : [];
        const left = el('div', 'flex-grow-1', main, under.some(Boolean) ? el('div', 'small text-muted d-flex flex-wrap align-items-center gap-1 mt-1', ...under) : null);
        left.style.minWidth = 0;
        let right;
        if (row.done) {
            right = el('div', 'small text-muted text-end', el('i', 'fas fa-check me-1'), row.done);
            if (undo) {
                const b = el('button', 'btn btn-sm btn-link p-0 d-block ms-auto', 'Undo');
                b.type = 'button';
                b.addEventListener('click', () => run(undo, row));
                right.append(b);
            }
        } else {
            right = row.none ? el('div', 'small text-muted text-nowrap', row.none) : slide(row, row.name || row.meal.label);
        }
        return el('div', 'd-flex align-items-center gap-3 py-2 border-top', left, right);
    }

    function draw() {
        card.hidden = !pass;
        if (!pass) return;
        $('title').textContent = pass.title;
        $('code').textContent = word + ' - ' + code();
        $('note').textContent = pass.note || '';
        $('rows').replaceChildren(...pass.people.map(drawRow));
    }

    return {
        /** A pass was read: seen and felt at once, the names come when the server has answered. */
        finding() {
            pass = null;
            draw();
            say('');
            finding.hidden = false;
            finding.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            if (navigator.vibrate) navigator.vibrate(80);
        },
        /** The pass (null: none), and why not. */
        show(answer) {
            finding.hidden = true;
            pass = answer.ok ? answer.data : (answer.errors.people ? answer.errors : null);
            draw();
            say(answer.ok ? '' : answer.message);
            // Nobody left on it: said so, "valid" would let someone in twice.
            if (answer.ok) confirmed(pass.people.some((row) => !row.done && !row.none) || !pass.people.some((row) => row.done) ? word + ' ' + code() + ' is valid' : 'Everyone on ' + word.toLowerCase() + ' ' + code() + ' is already ' + already);
            if (pass) saved(pass);
            (pass ? card : note).scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            if (!answer.ok && navigator.vibrate) navigator.vibrate([60, 60, 60]);
        },
        say,
        // Another pass in front of the camera waits meanwhile.
        busy: () => saving || pulling,
    };
};
</script>
