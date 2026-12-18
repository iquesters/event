{{--
    A seat plan, drawn as the hall looks from its back: the stage at the top, then
    each floor (Ground, Balcony) with its zones front to back, blocks side by side
    (Left, Centre, Right); rows a little bigger further back and curving round the
    stage, seats as chairs with their numbers on the back, round tables with their
    chairs, open areas; seats tinted by their price category (VIP, Gold…), aisles
    (a gap) and the seats nobody can choose (dashed, a cross).
    $map: EventSeating::map() for an event (taken seats coloured; point at one to
    see who) or venueMap() for a venue ($plan = true: each arrangement, to check it).
    $toggleUrl (a venue's plan): a click on a seat blocks it or frees it again (saved at once).
    $editable (the venue form's live plan): seats are buttons; the venue's page writes a click into
    the zone's "Seats nobody can choose", saved with the form.
--}}
@php($plan = $plan ?? false)
@php($toggleUrl = $toggleUrl ?? null)
@php($clickable = $toggleUrl || ($editable ?? false))
<div class="ev-plan small" @if ($toggleUrl) data-toggle-url="{{ $toggleUrl }}" @endif>
    <style>
        .ev-plan-house { display: grid; gap: .9rem; padding: .9rem .75rem 1rem; border-radius: var(--bs-border-radius-lg); background: linear-gradient(180deg, rgba(var(--bs-primary-rgb), .07), var(--bs-body-bg) 55%); }
        .ev-plan-stage { position: relative; margin: 0 auto .6rem; width: min(70%, 28rem); padding: .4rem 0 .45rem; border-radius: .6rem .6rem 50% 50% / .6rem .6rem .9rem .9rem; background: linear-gradient(180deg, var(--bs-body-bg), var(--bs-secondary-bg)); border: 1px solid var(--bs-border-color); color: var(--bs-secondary-color); text-align: center; font-size: .7rem; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; box-shadow: 0 5px 0 var(--bs-border-color), 0 14px 22px -8px rgba(var(--bs-primary-rgb), .35); }
        .ev-plan-zone { border: 1px solid var(--bs-border-color); border-top: 3px solid var(--zone); border-radius: var(--bs-border-radius-lg); padding: .75rem; background: var(--bs-body-bg); box-shadow: 0 2px 0 var(--bs-border-color); }
        .ev-plan-dot { display: inline-block; width: .7rem; height: .7rem; border-radius: 50%; background: var(--zone); margin-right: .35rem; }
        .ev-plan-rows { overflow-x: auto; padding-top: .6rem; }
        .ev-plan-rows-inner { display: inline-flex; min-width: 100%; flex-direction: column; align-items: center; gap: .3rem; }
        .ev-plan-row { display: flex; align-items: flex-start; gap: calc(.22rem * var(--s, 1)); white-space: nowrap; }
        .ev-plan-label { width: 1.6rem; flex: none; align-self: center; text-align: center; color: var(--bs-secondary-color); font-weight: 600; font-size: .7rem; }
        /* A chair seen from behind: the cushion beyond, the back (with its number) in front. */
        .ev-seat { position: relative; flex: none; width: calc(1.5rem * var(--s, 1)); height: calc(1.55rem * var(--s, 1)); padding: 0; border: 0; background: none; color: var(--bs-secondary-color); }
        .ev-seat-base { position: absolute; inset: 0 0 auto; height: 56%; border: 1px solid var(--bs-border-color); border-radius: .3rem; background: linear-gradient(180deg, #f1f2f6, #dfe2e9); }
        .ev-seat-back { position: absolute; inset: auto 11% 0; height: 70%; display: flex; align-items: center; justify-content: center; border: 1px solid var(--bs-border-color); border-radius: 42% 42% .22rem .22rem / 32% 32% .22rem .22rem; background: linear-gradient(180deg, #fff, #eef0f4); box-shadow: 0 2px 0 rgba(0, 0, 0, .12); font-size: calc(.56rem * var(--s, 1)); font-weight: 700; line-height: 1; }
        .ev-seat.is-taken .ev-seat-base { background: var(--zone); border-color: var(--zone); filter: brightness(.82); }
        .ev-seat.is-taken .ev-seat-back { background: var(--zone); border-color: var(--zone); color: #fff; }
        .ev-seat.is-blocked { opacity: .55; }
        .ev-seat.is-blocked .ev-seat-base, .ev-seat.is-blocked .ev-seat-back { background: var(--bs-secondary-bg); border-style: dashed; box-shadow: none; }
        .ev-seat.is-blocked .ev-seat-back { color: var(--bs-danger); }
        button.ev-seat { cursor: pointer; }
        button.ev-seat:hover .ev-seat-back, button.ev-seat:focus-visible .ev-seat-back { border-color: var(--bs-primary); }
        button.ev-seat:focus-visible { outline: 2px solid var(--bs-primary); outline-offset: 2px; border-radius: .3rem; }
        button.ev-seat:disabled { cursor: progress; }
        .ev-plan-aisle { width: .9rem; flex: none; }
        .ev-plan-key { display: flex; flex-wrap: wrap; gap: .9rem; color: var(--bs-secondary-color); align-items: center; }
        .ev-plan-key .ev-seat { --s: .8; margin-right: .3rem; vertical-align: middle; display: inline-block; }
        /* A price category tints its free seats. */
        .ev-cat .ev-seat:not(.is-taken):not(.is-blocked) .ev-seat-back { border-color: var(--cat); border-width: 1.5px; }
        .ev-cat .ev-seat:not(.is-taken):not(.is-blocked) .ev-seat-base { background: color-mix(in srgb, var(--cat) 28%, #fff); border-color: color-mix(in srgb, var(--cat) 50%, #fff); }
        .ev-plan-cat { display: inline-flex; align-items: center; gap: .3rem; }
        .ev-plan-cat i { width: .8rem; height: .8rem; border-radius: .2rem; background: var(--cat); display: inline-block; }
        .ev-plan-floor { display: flex; align-items: center; gap: .5rem; color: var(--bs-secondary-color); font-weight: 700; font-size: .72rem; letter-spacing: .1em; text-transform: uppercase; }
        .ev-plan-floor::before, .ev-plan-floor::after { content: ''; flex: 1; border-top: 1px dashed var(--bs-border-color); }
        .ev-plan-band { display: flex; gap: .75rem; align-items: flex-start; }
        .ev-plan-band > .ev-plan-zone { flex: 1 1 0; min-width: 0; }
        .ev-plan-arrangement { margin: 1rem 0 .5rem; font-weight: 700; }
        /* Round tables: a table with its chairs around it. */
        .ev-plan-tables { display: flex; flex-wrap: wrap; justify-content: center; gap: 1rem; padding-top: .6rem; }
        .ev-table { position: relative; width: 6.4rem; height: 6.4rem; flex: none; }
        .ev-table-top { position: absolute; inset: 1.45rem; border-radius: 50%; background: radial-gradient(circle at 35% 30%, #fff, var(--bs-secondary-bg)); border: 1px solid var(--bs-border-color); box-shadow: 0 3px 0 var(--bs-border-color); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: .7rem; color: var(--bs-secondary-color); }
        .ev-table .ev-seat { --s: .72; position: absolute; margin: 0 !important; transform: translate(-50%, -50%); }
    </style>

    @if ($preview ?? false)
        <p class="text-muted mb-2">How people will see it when they choose their seats. It changes as you type.@if ($editable ?? false) <strong>Click a seat</strong> so nobody can choose it (a pillar, the sound desk); click it again to free it.@endif Save to keep it.</p>
    @elseif ($plan)
        <p class="text-muted mb-2">How people see {{ $map['venue']['name'] ?? 'the venue' }} when they choose their seats.@if ($toggleUrl) <strong>Click a seat</strong> so nobody can choose it (a camera, a pillar, the sound desk); click it again to free it. Rows, aisles and entrances are in the venue's zones.@else To change it, edit the venue's zones.@endif</p>
    @endif
    <div class="ev-plan-key mb-2" style="--zone: var(--bs-primary)">
        <span><span class="ev-seat"><span class="ev-seat-base"></span><span class="ev-seat-back"></span></span>{{ $plan ? 'A seat' : 'Free' }}</span>
        @unless ($plan)<span><span class="ev-seat is-taken"><span class="ev-seat-base"></span><span class="ev-seat-back"></span></span>Taken (point at it to see who)</span>@endunless
        <span><span class="ev-seat is-blocked"><span class="ev-seat-base"></span><span class="ev-seat-back">×</span></span>Nobody can choose it</span>
        <span><span class="ev-plan-aisle d-inline-block border-bottom"></span> A gap: an aisle</span>
    </div>
    @if (! empty($map['categories']))
        <div class="ev-plan-key mb-2">
            @foreach ($map['categories'] as $category)
                <span class="ev-plan-cat" style="--cat: {{ $category['color'] }}"><i></i>{{ $category['name'] }}@if (! empty($category['tickets'])) · {{ collect($category['tickets'])->map(fn ($t) => $t['name'].' ₹'.number_format($t['price']))->implode(', ') }}@endif</span>
            @endforeach
        </div>
    @endif
    @if ($toggleUrl)<p class="ev-plan-status small mb-2" role="status" aria-live="polite"></p>@endif

    @php($catColors = collect($map['categories'] ?? [])->mapWithKeys(fn ($c) => [$c['name'] => $c['color']])->all())
    @php($arrangements = $plan ? ($map['arrangements'] ?? [null]) : [null])
    @foreach ($arrangements as $arrangement)
    @php($zonesHere = collect($map['zones'])->filter(fn ($z) => $arrangement === null || ($z['arrangement'] ?? null) === $arrangement)->values())
    @if (count($arrangements) > 1)<div class="ev-plan-arrangement">Set up as {{ $arrangement }}</div>@endif
    @php($floors = $zonesHere->groupBy(fn ($z) => $z['floor'] ?? ''))
    <div class="ev-plan-house">
        <div class="ev-plan-stage">Stage</div>
        @forelse ($floors as $floor => $floorZones)
            @if ($floors->count() > 1)<div class="ev-plan-floor">{{ $floor !== '' ? $floor : 'Ground' }}</div>@endif
            @php($bands = [])
            @foreach ($floorZones as $z)
                @php($lastBand = count($bands) - 1)
                @if (! empty($z['side']) && $lastBand >= 0 && $bands[$lastBand]['sided'] && ! in_array($z['side'], array_column($bands[$lastBand]['zones'], 'side'), true))
                    @php($bands[$lastBand]['zones'][] = $z)
                @else
                    @php($bands[] = ['sided' => ! empty($z['side']), 'zones' => [$z]])
                @endif
            @endforeach
            @foreach ($bands as $band)
            @php($order = ['left' => 0, 'centre' => 1, 'right' => 2])
            @php($bandZones = collect($band['zones'])->sortBy(fn ($z) => $order[$z['side'] ?? 'centre'] ?? 1)->values())
            @if ($band['sided'])<div class="ev-plan-band">@endif
            @foreach ($bandZones as $zone)
            @php($zoneCat = $zone['category'] ?? null)
            <section class="ev-plan-zone{{ $zoneCat ? ' ev-cat' : '' }}" style="--zone: {{ $zoneCat ? ($catColors[$zoneCat] ?? $zone['color']) : $zone['color'] }};@if ($zoneCat) --cat: {{ $catColors[$zoneCat] ?? $zone['color'] }};@endif" data-zone="{{ $zone['uid'] }}">
                <div class="d-flex flex-wrap justify-content-between gap-2">
                    <div class="fw-semibold"><span class="ev-plan-dot"></span>{{ $zone['name'] }}@if ($zoneCat)<span class="text-muted fw-normal"> · {{ $zoneCat }}</span>@endif @if ($zone['gate'])<span class="text-muted fw-normal"> · Entrance: {{ $zone['gate'] }}</span>@endif</div>
                    <div class="text-muted">
                        @if ($plan)
                            <span data-capacity>{{ $zone['capacity'] }}</span> {{ $zone['numbered'] ? 'seats' : 'places' }}{{ $zone['numbered'] ? (! empty($zone['tables']) ? ' at ' : ' in ').count($zone['rows']).' '.(! empty($zone['tables']) ? (count($zone['rows']) === 1 ? 'table' : 'tables') : (count($zone['rows']) === 1 ? 'row' : 'rows')) : '' }}
                        @else
                            {{ $zone['capacity'] - $zone['left'] }} of {{ $zone['capacity'] }} taken
                        @endif
                        @if ($zone['tickets']) · {{ collect($zone['tickets'])->pluck('name')->implode(', ') }}@endif
                    </div>
                </div>
                @if (! empty($zone['tables']))
                    <div class="ev-plan-tables">
                        @foreach ($zone['rows'] as $row)
                            @php($taken = array_flip($row['taken'] ?? []))
                            @php($blocked = array_flip($row['blocked'] ?? []))
                            @php($rowCat = $row['category'] ?? null)
                            <div class="ev-table{{ $rowCat ? ' ev-cat' : '' }}" @if ($rowCat) style="--cat: {{ $catColors[$rowCat] ?? 'var(--zone)' }}" @endif title="Table {{ $row['label'] }}{{ $rowCat ? ' · '.$rowCat : '' }}">
                                <div class="ev-table-top">{{ $row['label'] }}</div>
                                @for ($n = 1; $n <= $row['count']; $n++)
                                    @php($angle = deg2rad(-90 + 360 * ($n - 1) / $row['count']))
                                    @php($pos = 'left: '.round(50 + 40 * cos($angle), 1).'%; top: '.round(50 + 40 * sin($angle), 1).'%;')
                                    @php($who = $row['names'][$n] ?? null)
                                    @php($isBlocked = isset($blocked[$n]))
                                    @php($title = 'Table '.$row['label'].', seat '.$n.($isBlocked ? ' · nobody can choose it' : '').($who ? ' · '.$who : ''))
                                    @if ($clickable)
                                        <button type="button" class="ev-seat{{ $isBlocked ? ' is-blocked' : '' }}" style="{{ $pos }}" data-row="{{ $row['label'] }}" data-n="{{ $n }}" title="{{ $title }}" aria-pressed="{{ $isBlocked ? 'true' : 'false' }}" aria-label="Table {{ $row['label'] }} seat {{ $n }}{{ $isBlocked ? ', nobody can choose it' : '' }}"><span class="ev-seat-base"></span><span class="ev-seat-back">{{ $isBlocked ? '×' : $n }}</span></button>
                                    @else
                                        <span class="ev-seat{{ isset($taken[$n]) ? ' is-taken' : '' }}{{ $isBlocked ? ' is-blocked' : '' }}" style="{{ $pos }}" title="{{ $title }}"><span class="ev-seat-base"></span><span class="ev-seat-back">{{ $isBlocked ? '×' : $n }}</span></span>
                                    @endif
                                @endfor
                            </div>
                        @endforeach
                    </div>
                @elseif ($zone['numbered'])
                    @php($rowCount = count($zone['rows']))
                    <div class="ev-plan-rows">
                        <div class="ev-plan-rows-inner">
                            @foreach ($zone['rows'] as $r => $row)
                                @php($taken = array_flip($row['taken'] ?? []))
                                @php($blocked = array_flip($row['blocked'] ?? []))
                                {{-- Further back, a little bigger; the middle of a row a little further from the stage. --}}
                                @php($scale = $rowCount > 1 ? round(0.82 + 0.18 * $r / ($rowCount - 1), 3) : 1)
                                @php($middle = ($row['count'] + 1) / 2)
                                @php($curve = min(10, 2 + $row['count'] * 0.25))
                                @php($rowCat = $row['category'] ?? null)
                                <div class="ev-plan-row{{ $rowCat ? ' ev-cat' : '' }}" style="--s: {{ $scale }};@if ($rowCat) --cat: {{ $catColors[$rowCat] ?? 'var(--zone)' }};@endif" @if ($rowCat) title="Row {{ $row['label'] }} · {{ $rowCat }}" @endif>
                                    <span class="ev-plan-label">{{ $row['label'] }}</span>
                                    @for ($n = 1; $n <= $row['count']; $n++)
                                        @php($who = $row['names'][$n] ?? null)
                                        @php($off = $row['count'] > 1 ? round($curve * (1 - (($n - $middle) / max($middle - 1, 1)) ** 2), 1) : 0)
                                        @php($isBlocked = isset($blocked[$n]))
                                        @php($title = $row['label'].$n.($isBlocked ? ' · nobody can choose it' : '').($who ? ' · '.$who : ''))
                                        @if ($clickable)
                                            <button type="button" class="ev-seat{{ $isBlocked ? ' is-blocked' : '' }}" style="margin-top: {{ $off }}px" data-row="{{ $row['label'] }}" data-n="{{ $n }}" title="{{ $title }}" aria-pressed="{{ $isBlocked ? 'true' : 'false' }}" aria-label="Seat {{ $row['label'].$n }}{{ $isBlocked ? ', nobody can choose it' : '' }}"><span class="ev-seat-base"></span><span class="ev-seat-back">{{ $isBlocked ? '×' : $n }}</span></button>
                                        @else
                                            <span class="ev-seat{{ isset($taken[$n]) ? ' is-taken' : '' }}{{ $isBlocked ? ' is-blocked' : '' }}" style="margin-top: {{ $off }}px" title="{{ $title }}"><span class="ev-seat-base"></span><span class="ev-seat-back">{{ $isBlocked ? '×' : $n }}</span></span>
                                        @endif
                                        @if (in_array($n, $zone['aisles'], true) && $n < $row['count'])<span class="ev-plan-aisle"></span>@endif
                                    @endfor
                                    <span class="ev-plan-label">{{ $row['label'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @else
                    @unless ($plan)
                        <div class="progress mt-2" role="progressbar" aria-label="{{ $zone['name'] }} taken" style="height:.6rem"><div class="progress-bar" style="width: {{ $zone['capacity'] ? round(100 * ($zone['capacity'] - $zone['left']) / $zone['capacity']) : 0 }}%; background: {{ $zone['color'] }}"></div></div>
                    @endunless
                    <div class="text-muted mt-1">Open: no seat numbers (people choose how many places).</div>
                @endif
            </section>
            @endforeach
            @if ($band['sided'])</div>@endif
            @endforeach
        @empty
            <p class="text-muted mb-0">No zones yet.</p>
        @endforelse
    </div>
    @endforeach

    @if ($toggleUrl)
        <script>
            // A click on a seat: nobody can choose it, or people can again (saved at once).
            // The record's other parts are drawn again, so the venue's form shows the new list.
            (() => {
                const plans = document.querySelectorAll('.ev-plan[data-toggle-url]:not([data-ready])');
                plans.forEach((plan) => {
                    plan.dataset.ready = '1';
                    const status = plan.querySelector('.ev-plan-status');
                    const say = (text, bad) => { status.textContent = text; status.className = 'ev-plan-status small mb-2 ' + (bad ? 'text-danger' : 'text-success'); };
                    plan.addEventListener('click', async (event) => {
                        const seat = event.target.closest('button.ev-seat[data-row]');
                        if (!seat || seat.disabled) return;
                        const zone = seat.closest('[data-zone]');
                        seat.disabled = true;
                        try {
                            const response = await fetch(plan.dataset.toggleUrl, {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                                },
                                body: JSON.stringify({ zone: zone.dataset.zone, row: seat.dataset.row, number: Number(seat.dataset.n) }),
                            });
                            const result = await response.json().catch(() => ({}));
                            if (!response.ok || !result.success) {
                                throw new Error(result.errors?.seat?.[0] || result.message || 'The seat could not be changed. Reload the page and try again.');
                            }
                            const blocked = !!result.data.blocked;
                            const label = seat.closest('.ev-table') ? 'Table ' + seat.dataset.row + ', seat ' + seat.dataset.n : seat.dataset.row + seat.dataset.n;
                            seat.classList.toggle('is-blocked', blocked);
                            seat.setAttribute('aria-pressed', blocked ? 'true' : 'false');
                            seat.setAttribute('aria-label', (seat.closest('.ev-table') ? '' : 'Seat ') + label + (blocked ? ', nobody can choose it' : ''));
                            seat.title = label + (blocked ? ' · nobody can choose it' : '');
                            seat.querySelector('.ev-seat-back').textContent = blocked ? '×' : seat.dataset.n;
                            const capacity = zone.querySelector('[data-capacity]');
                            if (capacity) capacity.textContent = result.data.capacity;
                            say(result.message, false);
                            plan.dispatchEvent(new CustomEvent('ui:record-changed', { bubbles: true }));
                        } catch (error) {
                            say(error.message, true);
                        } finally {
                            seat.disabled = false;
                        }
                    });
                });
            })();
        </script>
    @endif
</div>
