{{-- The script every screen for the hall starts with, inside its own function: small helpers and the party poppers (a box #party). --}}
    const $ = (id) => document.getElementById(id);
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
    /** The screen stands upright. */
    const tall = matchMedia('(orientation: portrait)');
    /** --u in pixels. */
    const unit = () => tall.matches ? Math.min(innerWidth * .017778, innerHeight / 100) : Math.min(innerWidth / 100, innerHeight * .017778);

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
