{{--
    The page to scan passes, made for a phone and kept to what crew need: check-in and the food
    counter are this one component. The event's numbers, big, on top; the scan box (partials/scanner);
    everyone on the pass with a slide for each (partials/pass-people). Where it is and the way back
    are in Shoz's own breadcrumb (EventServiceProvider).

        @include('event::partials.scan-page', [
            'title' => 'Food',                    // for screen readers
            'places' => [value => ['name' => 'Entrance', 'detail' => 'Today']], 'at' => $value,    // shown when there are several
        ])
        scanPage({
            label: 'Give Food',                    // on the slide
            read: (code) => passAsk(…),            // the pass
            save: (row, pass) => passAsk(…),       // one person
            undo: (row, pass) => passAsk(…),       // null: not for crew
            told: (row) => row.name + ' …',        // in the snackbar, once the slide is saved
            already: 'checked in',                 // in the snackbar, when nobody on the pass is left
            start: totals,                         // the numbers as they are now
            numbers: (pass) => [{ name: 'Veg', done: 2, of: 18 }],    // of a pass, or of start
        });
--}}
<div class="d-grid gap-3 mx-auto" style="grid-template-columns: minmax(0, 1fr); max-width: 560px;" id="scan-page">
    <h1 class="visually-hidden">{{ $title }}</h1>

    <div class="card border-0 shadow-sm"><div class="card-body py-2 px-2 d-flex flex-wrap justify-content-around column-gap-3 text-center" id="scan-numbers"></div></div>

    {{-- Several days, or sessions with their own door: the right one is chosen already. One place: nothing to choose, nothing shown. --}}
    @if (count($places ?? []) > 1)
        <details class="card border-0 shadow-sm" id="scan-place">
            <summary class="card-body py-3 d-flex align-items-center gap-3">
                <i class="fas fa-fw fa-location-dot fs-4 text-primary"></i>
                <span class="flex-grow-1 lh-sm">
                    <span class="d-block fs-5 fw-semibold text-break">{{ $places[$at]['name'] }}</span>
                    <span class="d-block text-muted">{{ $places[$at]['detail'] }}</span>
                </span>
                <span class="text-primary">Change</span>
            </summary>
            <div class="list-group list-group-flush border-top">
                @foreach ($places as $value => $place)
                    <a href="?at={{ $value }}" class="list-group-item list-group-item-action py-3 d-flex align-items-center gap-3" @if ($value === $at) aria-current="true" @endif>
                        <i class="fas fa-fw fa-check text-primary {{ $value === $at ? '' : 'invisible' }}"></i>
                        <span class="lh-sm">
                            <span class="d-block fs-5 text-break">{{ $place['name'] }}</span>
                            <span class="d-block text-muted">{{ $place['detail'] }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </details>
    @endif

    @include('event::partials.scanner')
    @include('event::partials.pass-people')
</div>

<script>
window.scanPage = ({ label, read, save, undo = null, told, already, start, numbers }) => {
    const part = (tag, look, words) => Object.assign(document.createElement(tag), { className: look, textContent: words });
    // "13 of 181 checked in"; several kinds of food side by side, all in one line.
    const draw = (counted) => document.getElementById('scan-numbers').replaceChildren(...numbers(counted).map((number, i, all) => {
        const one = part('div', 'text-nowrap', '');
        one.append(part('span', 'fw-semibold ' + (all.length > 1 ? 'fs-4' : 'fs-3'), number.done), part('span', all.length > 1 ? 'small' : 'fs-5', ' of ' + number.of + ' ' + number.name));
        return one;
    }));
    draw(start);
    const list = passPeople({ label, save, undo, told, already, saved: draw });
    passScanner(async (code) => {
        list.finding();
        list.show(await read(code));
    }, { wait: list.busy });

    return { draw, busy: list.busy };
};
</script>
