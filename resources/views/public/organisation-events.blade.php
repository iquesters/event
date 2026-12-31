{{--
    The organisation's public page (organisation module, /o/{uid}): its public events in two
    tabs, Upcoming and Past (up to 6 each), always both (an empty one says so); Upcoming
    opens first, else Past. Uses that page's styles (.op-card, .op-label, .op-btn, --op-from).
    $upcoming, $past: collections of Event.
--}}
@php
    $tabs = ['upcoming' => $upcoming, 'past' => $past];
    // Upcoming first; Past when nothing is coming up.
    $open = $upcoming->isNotEmpty() ? 'upcoming' : 'past';
    $empty = ['upcoming' => 'No events coming up right now. Check back soon.', 'past' => 'No past events yet.'];
@endphp
<section class="op-card p-3 p-md-4 op-events">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="op-label">Events</div>
        <div class="op-tabs d-inline-flex p-1 gap-1" role="tablist">
                @foreach ($tabs as $key => $list)
                    <button type="button" role="tab" class="op-tab {{ $key === $open ? 'active' : '' }}" data-tab="{{ $key }}" aria-selected="{{ $key === $open ? 'true' : 'false' }}">
                        {{ $key === 'upcoming' ? 'Upcoming' : 'Past' }} <span class="op-tab-count">{{ $list->count() }}</span>
                    </button>
                @endforeach
            </div>
    </div>

    @foreach ($tabs as $key => $list)
        <div class="d-grid gap-3 {{ $key === $open ? '' : 'd-none' }}" data-panel="{{ $key }}" role="tabpanel">
            @if ($list->isEmpty())
                <p class="text-muted small mb-0 py-2">{{ $empty[$key] }}</p>
            @endif
            @foreach ($list as $event)
                @php([, $from, $to] = $event->themeColors())
                <a href="{{ route('events.public', $event->uid) }}" class="op-event d-flex gap-3 align-items-center text-decoration-none text-reset p-2 rounded-4 {{ $key === 'past' ? 'op-event-past' : '' }}">
                    <div class="flex-shrink-0 rounded-4 overflow-hidden" style="width: 6.5rem; aspect-ratio: 4 / 3; background: linear-gradient(135deg, {{ $from }}, {{ $to }});">
                        @if ($event->coverUrl())
                            <img src="{{ $event->coverUrl() }}" alt="" class="w-100 h-100" style="object-fit: cover;">
                        @else
                            <div class="w-100 h-100 d-flex flex-column align-items-center justify-content-center text-white">
                                <div class="text-uppercase fw-semibold" style="font-size: .65rem; letter-spacing: .1em;">{!! \Iquesters\Foundation\Support\LocalTime::html($event->localStart(), 'month') !!}</div>
                                <div class="fw-bold" style="font-size: 1.6rem; line-height: 1;">{!! \Iquesters\Foundation\Support\LocalTime::html($event->localStart(), 'daynum') !!}</div>
                            </div>
                        @endif
                    </div>
                    <div class="min-w-0 flex-grow-1">
                        <div class="small fw-semibold" style="color: {{ $key === 'past' ? '#6b7083' : $from }};">
                            @if ($key === 'past'){!! \Iquesters\Foundation\Support\LocalTime::html($event->localStart(), 'date') !!}@else{!! \Iquesters\Foundation\Support\LocalTime::html($event->localStart(), 'daytime', true) !!}@endif
                            @if ($key === 'past')<span class="badge rounded-pill text-bg-light border ms-1 fw-semibold">Past</span>@endif
                        </div>
                        <div class="fw-bold text-truncate">{{ $event->title }}</div>
                        <div class="small text-muted text-truncate">
                            <i class="fas {{ $event->isOnline() ? 'fa-video' : 'fa-location-dot' }} me-1"></i>{{ $event->isOnline() ? 'Online' : ($event->venue ?: 'Venue to be announced') }}{{ $event->isHybrid() ? ' · or online' : '' }}
                        </div>
                    </div>
                    <span class="op-btn op-btn-outline d-none d-sm-inline-flex py-2 px-3 small flex-shrink-0">
                        {{ $key === 'past' ? 'See event' : ($event->isBookedElsewhere() ? \Iquesters\Event\Support\BookingLink::label($event) : ($event->is_paid ? \Iquesters\Event\Support\EventWords::t('Get tickets') : 'Register')) }}<i class="fas fa-arrow-right"></i>
                    </span>
                </a>
            @endforeach
        </div>
    @endforeach
</section>
<style>
    .op-events .op-event { background: #fff; border: 1px solid #eceef3; }
    .op-events .op-event:hover { border-color: color-mix(in srgb, var(--op-from) 40%, #eceef3); box-shadow: 0 6px 18px rgba(20, 20, 40, .06); }
    .op-events .op-event-past { opacity: .85; }
    .op-tabs { background: #f1f2f6; border-radius: 999px; }
    .op-tab { border: 0; background: transparent; border-radius: 999px; padding: .35rem .9rem; font-size: .85rem; font-weight: 600; color: #4b5064; }
    .op-tab.active { background: #fff; color: var(--op-from); box-shadow: 0 2px 6px rgba(20, 20, 40, .08); }
    .op-tab-count { font-size: .7rem; font-weight: 700; padding: .05rem .45rem; border-radius: 999px; background: color-mix(in srgb, var(--op-from) 10%, #fff); color: var(--op-from); margin-left: .2rem; }
</style>
<script>
    (function () {
        const root = document.currentScript.previousElementSibling.previousElementSibling;
        root.querySelectorAll('[data-tab]').forEach((tab) => tab.addEventListener('click', () => {
            root.querySelectorAll('[data-tab]').forEach((t) => { const on = t === tab; t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
            root.querySelectorAll('[data-panel]').forEach((p) => p.classList.toggle('d-none', p.dataset.panel !== tab.dataset.tab));
        }));
    })();
</script>
