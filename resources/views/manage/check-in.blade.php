@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Check-in', $event->title]))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('Check people in at the entrance'))

@section('content')
{{-- Check-in at the entrance: the phone camera reads the pass's QR, or its short code is typed in
     (partials/scanner). Each answer shows who it is, with Undo, and the running count. --}}
<div class="d-grid gap-3 mx-auto" style="grid-template-columns: minmax(0, 1fr); max-width: 560px;"
     id="check-in"
     data-store="{{ route('events.manage.check-in.store', $event->uid) }}"
     data-undo="{{ route('events.manage.check-in.undo', $event->uid) }}"
     data-at="{{ $at ?? '' }}">

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        @if ($manages)
            <a href="{{ route('events.manage.attendees', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Attendees</a>
        @else
            <a href="{{ route('events.crew.show', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Crew</a>
        @endif
        <div class="small text-muted"><span class="fw-semibold text-body" data-ci="checked">{{ $counts['checked_in'] }}</span> of <span data-ci="expected">{{ $counts['expected'] }}</span> people in</div>
    </div>

    <div>
        <h1 class="fs-5 mb-0">Check-in</h1>
        <div class="small text-muted">{{ $event->title }}</div>
    </div>

    {{-- Days and sessions: the entrance of a day, or a limited session's own door. --}}
    @if (! empty($places))
        <form method="get" class="d-grid gap-1">
            <label for="ci-at" class="form-label small fw-semibold mb-0">Checking in at</label>
            <select id="ci-at" name="at" class="form-select" onchange="this.form.submit()">
                @foreach ($places as $value => $label)
                    <option value="{{ $value }}" @selected($value === $at)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="form-text mt-0">An entrance lets each pass in once that day. A session's door lets in only those with seats there.</div>
            <noscript><button type="submit" class="btn btn-sm btn-outline-secondary">Change</button></noscript>
        </form>
    @endif

    @include('event::partials.scanner')

    {{-- The answer for the last pass. --}}
    <div class="alert d-none mb-0" role="status" aria-live="polite" data-ci="result">
        <div class="fw-semibold" data-ci="message"></div>
        <div class="small" data-ci="detail"></div>
        <button type="button" class="btn btn-sm btn-link px-0 d-none" data-ci="undo">Undo</button>
    </div>
</div>

<script>
(() => {
    const root = document.getElementById('check-in');
    const $ = (k) => root.querySelector('[data-ci="' + k + '"]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let lastUid = null;

    async function send(url, code) {
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ code, at: root.dataset.at || '' }),
        });
        let data = null;
        try { data = await res.json(); } catch (e) {}
        return data || { success: false, result: 'error', message: res.status === 429 ? 'Too many tries. Wait a moment.' : 'Could not reach the server. Try again.' };
    }

    function show(data, undoable) {
        const box = $('result');
        const tone = { checked_in: data.note ? 'warning' : 'success', undone: 'secondary', already: 'warning', not_confirmed: 'warning' }[data.result] || 'danger';
        box.className = 'alert mb-0 alert-' + tone;
        $('message').textContent = data.message;
        const r = data.registration;
        const parts = [];
        if (r) {
            if (r.people > 1) parts.push(r.people + ' people' + (r.names && r.names.length ? ': ' + r.names.join(', ') : ''));
            parts.push(r.status_label);
            if (r.seats && r.seats.length) parts.push('Seats: ' + r.seats.join(', '));
        }
        if (data.note) parts.push(data.note);
        $('detail').textContent = parts.join(' · ');
        lastUid = r ? r.uid : null;
        $('undo').classList.toggle('d-none', !(undoable && lastUid));
        if (data.counts) {
            $('checked').textContent = data.counts.checked_in;
            $('expected').textContent = data.counts.expected;
        }
        if (navigator.vibrate) navigator.vibrate(data.result === 'checked_in' ? 80 : [60, 60, 60]);
    }

    const scanner = passScanner(async (code) => {
        const data = await send(root.dataset.store, code);
        show(data, data.result === 'checked_in' || data.result === 'already');
    });

    $('undo').addEventListener('click', async () => {
        if (!lastUid) return;
        const data = await send(root.dataset.undo, lastUid);
        show(data, false);
        scanner.forget();
    });
})();
</script>
@endsection
