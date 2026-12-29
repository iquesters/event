{{--
    A pass read by the phone's camera (its QR), or its code typed in: check-in and the food counter.
    The page starts it after including this:

        const scanner = passScanner(async (code) => { … });      // one code at a time
        const scanner = passScanner(read, { oncePerPass: true });  // not again while the camera still sees it
        scanner.forget();                                          // the same pass may be read again at once
--}}
<div class="card border-0 shadow-sm" id="pass-scanner">
    <div class="card-body d-grid gap-2">
        {{-- The camera. Hidden until started; some browsers need a tap first. --}}
        <div class="ratio ratio-1x1 bg-dark rounded overflow-hidden d-none" data-scan="frame">
            <video data-scan="video" playsinline muted class="w-100 h-100" style="object-fit: cover;"></video>
        </div>
        <button type="button" class="btn btn-primary" data-scan="start"><i class="fas fa-fw fa-camera"></i> Scan passes with the camera</button>
        <button type="button" class="btn btn-outline-secondary d-none" data-scan="stop"><i class="fas fa-fw fa-stop"></i> Stop the camera</button>
        <div class="small text-danger d-none" data-scan="error"></div>

        <form class="d-grid gap-1" data-scan="form" autocomplete="off">
            <label for="pass-code" class="form-label small mb-0">{{ \Iquesters\Event\Support\EventWords::t('Or type the 6-character code on the ticket') }}</label>
            <div class="d-flex gap-2">
                <input type="text" class="form-control text-uppercase" id="pass-code" name="code" placeholder="K7M 4QX" autocapitalize="characters" autocorrect="off" spellcheck="false" data-scan="code">
                <button type="submit" class="btn btn-outline-primary text-nowrap">Check</button>
            </div>
        </form>
    </div>
</div>

<script>
window.passScanner = (read, { oncePerPass = false } = {}) => {
    const root = document.getElementById('pass-scanner');
    const $ = (k) => root.querySelector('[data-scan="' + k + '"]');
    let stream = null, detector = null, busy = false, last = { code: '', at: 0 }, jsQRLoaded = null;

    async function take(code) {
        code = (code || '').trim();
        if (!code || busy) return;
        // The camera sees the same pass many times a second: once per 4 seconds is enough.
        if (code === last.code && Date.now() - last.at < 4000) {
            if (oncePerPass) last.at = Date.now();
            return;
        }
        last = { code, at: Date.now() };
        busy = true;
        try { await read(code); } finally { busy = false; last.at = Date.now(); }
    }

    $('form').addEventListener('submit', (e) => {
        e.preventDefault();
        last = { code: '', at: 0 };
        take($('code').value);
        $('code').value = '';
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
    async function look(video) {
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
            const code = await look($('video'));
            if (code) await take(code);
        } catch (e) {}
        setTimeout(loop, 250);
    }

    async function start() {
        const err = $('error');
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

    return { forget: () => { last = { code: '', at: 0 }; } };
};
</script>
