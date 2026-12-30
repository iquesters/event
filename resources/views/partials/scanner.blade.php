{{--
    A pass read by the phone's camera (its QR), or its code typed in: check-in and the food counter.
    The page starts it after including this:

        passScanner(async (code) => { … });          // one code at a time; the camera closes when it has read one
        passScanner(read, { wait: () => true });     // nothing is read while this says so
--}}
<style>#pass-code::placeholder { text-transform: none; }</style>
<div class="card border-0 shadow-sm" id="pass-scanner">
    <div class="card-body d-grid gap-2">
        <button type="button" class="btn btn-primary" data-scan="start"><i class="fas fa-fw fa-camera"></i> Scan Pass</button>
        <button type="button" class="btn btn-outline-secondary d-none" data-scan="stop"><i class="fas fa-fw fa-stop"></i> Close Camera</button>
        {{-- The camera. Hidden until started; it opens under the button, which stays where it is, in place of the code box. --}}
        <div class="ratio ratio-1x1 bg-dark rounded overflow-hidden d-none" data-scan="frame">
            <video data-scan="video" playsinline muted class="w-100 h-100" style="object-fit: cover;"></video>
        </div>
        <div class="small text-danger d-none" data-scan="error"></div>

        <form class="d-flex gap-2" data-scan="form" autocomplete="off">
            <label for="pass-code" class="visually-hidden">{{ \Iquesters\Event\Support\EventWords::t('Or type the 6-character code on the ticket') }}</label>
            <input type="text" class="form-control text-uppercase" id="pass-code" name="code" placeholder="Type code" autocapitalize="characters" autocorrect="off" spellcheck="false" data-scan="code">
            <button type="submit" class="btn btn-outline-primary">Find</button>
        </form>
    </div>
</div>

<script>
window.passScanner = (read, { wait = () => false } = {}) => {
    const root = document.getElementById('pass-scanner');
    const $ = (k) => root.querySelector('[data-scan="' + k + '"]');
    let stream = null, detector = null, busy = false, jsQRLoaded = null;

    async function take(code) {
        code = (code || '').trim();
        if (!code || busy || wait()) return;
        busy = true;
        try { await read(code); } finally { busy = false; }
    }

    $('form').addEventListener('submit', (e) => {
        e.preventDefault();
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
        const code = await look($('video')).catch(() => null);
        // One pass for each tap on the button: the names are seen, and the next pass isn't read by accident.
        if (code && stream && !busy && !wait()) {
            stop();
            return take(code);
        }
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
            $('form').classList.replace('d-flex', 'd-none');
            loop();
        } catch (e) {
            stop();
            err.textContent = e && e.name === 'NotAllowedError'
                ? 'The camera is blocked. Allow it in the browser, or type the code.'
                : 'The camera could not start. Type the code instead.';
            err.classList.remove('d-none');
        }
    }

    function stop() {
        if (stream) stream.getTracks().forEach((t) => t.stop());
        stream = null;
        $('frame').classList.add('d-none');
        $('start').classList.remove('d-none');
        $('stop').classList.add('d-none');
        $('form').classList.replace('d-none', 'd-flex');
    }

    $('start').addEventListener('click', start);
    $('stop').addEventListener('click', stop);
    window.addEventListener('pagehide', stop);
};
</script>
