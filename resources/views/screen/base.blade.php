{{-- The style every screen for the hall starts from, inside its <style>: the colours, the event's head, the blocks that float and the party poppers. --}}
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
        .stage { grid-area: stage; position: relative; min-height: 0; margin-bottom: calc(var(--u) * 1.2); }
        .flow { position: relative; flex: 1; min-height: 0; margin: 0 calc(var(--u) * -3.6); overflow: hidden; -webkit-mask-image: linear-gradient(transparent, #000 10%, #000 86%, transparent); mask-image: linear-gradient(transparent, #000 10%, #000 86%, transparent); }
        .space { position: absolute; inset: 0 3vw 0 3.1vw; perspective: 72vw; }
        /* A solid block: a lit front, and its side and its underside, which is the front repeated step by step behind itself (--lean: to which side). */
        .tone-0 { --front: var(--card); --depth: var(--side); } .tone-1 { --front: var(--card-1); --depth: var(--side-1); } .tone-2 { --front: var(--card-2); --depth: var(--side-2); }
        .tone-0, .tone-1, .tone-2 { --solid: inset 0 calc(var(--u) * .09) 0 var(--card-light), inset 0 calc(var(--u) * -.1) calc(var(--u) * .2) rgba(0, 0, 0, .18), calc(var(--u) * 0.055 * var(--lean)) calc(var(--u) * 0.075) 0 var(--depth), calc(var(--u) * 0.110 * var(--lean)) calc(var(--u) * 0.150) 0 var(--depth), calc(var(--u) * 0.165 * var(--lean)) calc(var(--u) * 0.225) 0 var(--depth), calc(var(--u) * 0.220 * var(--lean)) calc(var(--u) * 0.300) 0 var(--depth), calc(var(--u) * 0.275 * var(--lean)) calc(var(--u) * 0.375) 0 var(--depth), calc(var(--u) * 0.330 * var(--lean)) calc(var(--u) * 0.450) 0 var(--depth), calc(var(--u) * 0.385 * var(--lean)) calc(var(--u) * 0.525) 0 var(--depth), calc(var(--u) * 0.440 * var(--lean)) calc(var(--u) * 0.600) 0 var(--depth), calc(var(--u) * 0.495 * var(--lean)) calc(var(--u) * 0.675) 0 var(--depth), calc(var(--u) * 0.550 * var(--lean)) calc(var(--u) * 0.750) 0 var(--depth), calc(var(--u) * 0.605 * var(--lean)) calc(var(--u) * 0.825) 0 var(--depth), calc(var(--u) * 0.660 * var(--lean)) calc(var(--u) * 0.900) 0 var(--depth), calc(var(--u) * 0.715 * var(--lean)) calc(var(--u) * 0.975) 0 var(--depth), calc(var(--u) * .9 * var(--lean)) calc(var(--u) * 2.3) calc(var(--u) * 2) var(--card-shadow); }
        /* Something new: a party popper in both lower corners, over everything but the QR code, for a few seconds (party() in screen/tools). */
        .party { position: absolute; inset: 0; z-index: 3; overflow: hidden; pointer-events: none; }
        .party > * { position: absolute; left: 0; top: 0; will-change: transform, opacity; }
        .party .popper { font-size: calc(var(--u) * 7); line-height: 1; }
        .party .paper { width: calc(var(--u) * .95); height: calc(var(--u) * 1.45); border-radius: calc(var(--u) * .16); }
        .party .paper.dot { height: calc(var(--u) * .95); border-radius: 50%; }
        .party .paper.ribbon { width: calc(var(--u) * .45); height: calc(var(--u) * 2.9); border-radius: calc(var(--u) * .2); }
        footer { grid-area: foot; display: flex; justify-content: flex-end; align-items: center; min-height: calc(var(--u) * 2.4); color: var(--muted); font-size: calc(var(--u) * 1.2); }
        .empty { font-size: calc(var(--u) * 3); font-weight: 700; text-wrap: balance; }
        /* A screen that stands upright. */
        @media (orientation: portrait) {
            :root { --u: min(1.7778vw, 1vh); }
        }
