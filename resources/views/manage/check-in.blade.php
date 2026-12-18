@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Check-in', $event->title]))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('Check people in at the entrance'))

@section('content')
{{-- Check-in at the entrance: the phone camera reads the pass's QR (the registration code), or
     the code is typed in. Each answer shows who it is, with Undo, and the running count. --}}
<div class="d-grid gap-3 mx-auto" style="grid-template-columns: minmax(0, 1fr); max-width: 560px;"
     id="check-in"
     data-store="{{ route('events.manage.check-in.store', $event->uid) }}"
     data-undo="{{ route('events.manage.check-in.undo', $event->uid) }}"
     data-at="{{ $at ?? '' }}">

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('events.manage.attendees', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Attendees</a>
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

    {{-- The camera. Hidden until started; some browsers need a tap first. --}}
    <div class="card border-0 shadow-sm">
        <div class="card-body d-grid gap-2">
            <div class="ratio ratio-1x1 bg-dark rounded overflow-hidden d-none" data-ci="frame">
                <video data-ci="video" playsinline muted class="w-100 h-100" style="object-fit: cover;"></video>
            </div>
            <button type="button" class="btn btn-primary" data-ci="start"><i class="fas fa-fw fa-camera"></i> Scan passes with the camera</button>
            <button type="button" class="btn btn-outline-secondary d-none" data-ci="stop"><i class="fas fa-fw fa-stop"></i> Stop the camera</button>
            <div class="small text-danger d-none" data-ci="camera-error"></div>

            <form class="d-flex gap-2" data-ci="form" autocomplete="off">
                <input type="text" class="form-control" name="code" placeholder="Or type the code on the pass" aria-label="Pass code" data-ci="code">
                <button type="submit" class="btn btn-outline-primary text-nowrap">Check in</button>
            </form>
        </div>
    </div>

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
    let stream = null, detector = null, busy = false, last = { code: '', at: 0 }, lastUid = null, jsQRLoaded = null;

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

    async function checkIn(code) {
        code = (code || '').trim();
        if (!code || busy) return;
        // The camera sees the same pass many times a second: once per 4 seconds is enough.
        if (code === last.code && Date.now() - last.at < 4000) return;
        last = { code, at: Date.now() };
        busy = true;
        try {
            const data = await send(root.dataset.store, code);
            show(data, data.result === 'checked_in' || data.result === 'already');
        } finally { busy = false; }
    }

    $('form').addEventListener('submit', (e) => {
        e.preventDefault();
        last = { code: '', at: 0 };
        checkIn($('code').value);
        $('code').value = '';
    });

    $('undo').addEventListener('click', async () => {
        if (!lastUid) return;
        const data = await send(root.dataset.undo, lastUid);
        show(data, false);
        last = { code: '', at: 0 };
    });

    // QR reading: the browser's own BarcodeDetector where it has one, otherwise jsQR.
    function loadJsQR() {
        jsQRLoaded = jsQRLoaded || new Promise((ok, fail) => {
            const s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js';
            s.onload = ok; s.onerror = () => fail(new Error('The QR reader did not load.'));
            document.head.appendChild(s);
        });
        return jsQRLoaded;
    }

    const canvas = document.createElement('canvas');
    async function read(video) {
        if (detector) {
            const codes = await detector.detect(video);
            return codes.length ? codes[0].rawValue : null;
        }
        const w = video.videoWidth, h = video.videoHeight;
        if (!w || !h) return null;
        canvas.width = w; canvas.height = h;
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(video, 0, 0, w, h);
        const found = window.jsQR(ctx.getImageData(0, 0, w, h).data, w, h);
        return found ? found.data : null;
    }

    async function loop() {
        if (!stream) return;
        try {
            const code = await read($('video'));
            if (code) await checkIn(code);
        } catch (e) {}
        setTimeout(loop, 250);
    }

    async function start() {
        const err = $('camera-error');
        err.classList.add('d-none');
        try {
            if ('BarcodeDetector' in window && (await BarcodeDetector.getSupportedFormats()).includes('qr_code')) {
                detector = new BarcodeDetector({ formats: ['qr_code'] });
            } else {
                await loadJsQR();
            }
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
            const video = $('video');
            video.srcObject = stream;
            await video.play();
            $('frame').classList.remove('d-none');
            $('start').classList.add('d-none');
            $('stop').classList.remove('d-none');
            loop();
        } catch (e) {
            stop();
            err.textContent = e && e.name === 'NotAllowedError'
                ? 'The camera is blocked. Allow it in the browser, or type the code.'
                : (e && e.message) || 'The camera could not start. Type the code instead.';
            err.classList.remove('d-none');
        }
    }

    function stop() {
        if (stream) stream.getTracks().forEach((t) => t.stop());
        stream = null;
        $('frame').classList.add('d-none');
        $('start').classList.remove('d-none');
        $('stop').classList.add('d-none');
    }

    $('start').addEventListener('click', start);
    $('stop').addEventListener('click', stop);
    window.addEventListener('pagehide', stop);
})();
</script>
@endsection
