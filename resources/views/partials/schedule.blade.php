{{--
    Agenda (feature pack). First a small one: three sessions, on now or coming next. View more shows
    all of it in the same place: the event's days as tabs, each with its sessions in time order.
    $schedule: EventSchedule::payload(); $interactive: the members' event page (reserve, change days);
    $mySchedule, $myDaysFormId, $myDaysFormData: the viewer's own. One reserve or cancel form is shown
    at a time (?reserve={session} / ?unreserve={session}): a form schema is one form on the page.
--}}
@php
    $S = $schedule ?? null;
    $interactive = $interactive ?? false;
    $T = \Iquesters\Foundation\Support\LocalTime::class;
    $sessions = $S ? collect($S['days'])->flatMap(fn ($d) => $d['sessions']) : collect();
    $picked = $interactive ? $sessions->firstWhere('uid', request('reserve') ?: request('unreserve')) : null;
    $pickedReserve = $picked && request('reserve');
    $ticket = \Iquesters\Event\Support\EventWords::t('ticket');
    // A time changed during the event has the old one behind it: "11:40 AM (was 11:30 AM) – 12:10 PM".
    $time = function (array $s) use ($T) {
        $was = fn (string $key) => ! empty($s['planned_'.$key]) ? ' (was '.$T::show($s['planned_'.$key], 'time').')' : '';
        $start = $T::show($s['starts_at'], 'time').$was('starts_at');
        $end = $s['ends_at'] ? ' – '.$T::show($s['ends_at'], 'time') : '';

        return $start.$end.($was('starts_at') === '' ? $was('ends_at') : ''); // both changed: the start's old time says it
    };
    $cancelled = fn (array $s) => ($s['status'] ?? null) === 'cancelled';
    // Now, Over or Cancelled; nothing for one still to come.
    $tag = fn (array $s) => match (true) {
        $cancelled($s) => ['Cancelled', 'text-bg-danger'],
        ($s['status'] ?? null) === 'live' => ['Now', 'text-bg-success'],
        (bool) $s['over'] => ['Over', 'text-bg-secondary'],
        default => null,
    };
    $ahead = $sessions->where('over', false);
    $small = $sessions->count() > 3 ? ($ahead->isNotEmpty() ? $ahead : $sessions)->take(3)->values() : collect();
    $whole = $small->isEmpty() || $picked;
    // One that isn't on the event's first day shows its date.
    $onFirstDay = collect($S['days'][0]['sessions'] ?? [])->pluck('uid');
@endphp
@if ($S && count($S['days']))
<div class="card border-0 shadow-sm mt-3" id="schedule" data-agenda>
    <div class="card-body d-grid gap-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fs-6 mb-0"><i class="fas fa-fw fa-calendar-days"></i> Agenda</h6>
            @if (count($S['days']) > 1)<span class="small text-muted">{{ count($S['days']) }} days · one {{ $ticket }} for every day</span>@endif
        </div>

        @if ($interactive && ($S['ask_days'] ?? false) && collect($S['days'])->contains(fn ($d) => $d['coming'] !== null))
            {{-- The days they come, and changing them (form schema event-days-{uid}). --}}
            <div class="small">
                <i class="fas fa-fw fa-calendar-check text-success"></i>
                You're coming on {{ collect($S['days'])->where('coming', true)->pluck('label')->join(', ', ' and ') ?: 'no day yet' }}.
                @if ($myDaysFormId ?? null)
                    <a href="#my-days" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="my-days">Change days</a>
                @endif
            </div>
            @if ($myDaysFormId ?? null)
                <div class="collapse" id="my-days">
                    @include('userinterface::components.form', ['id' => $myDaysFormId, 'entity_uid' => $event->uid, 'formData' => json_encode($myDaysFormData ?? [])])
                </div>
            @endif
        @endif

        @if (! empty($mySchedule))
            <div>
                <div class="small fw-semibold mb-1">My agenda</div>
                <ul class="list-unstyled small mb-0 d-grid gap-1">
                    @foreach ($mySchedule as $mine)
                        <li><i class="fas fa-fw fa-chair text-primary"></i> {{ $mine['day'] }}, {{ $time($mine) }} · <strong>{{ $mine['title'] }}</strong>@if ($mine['room']) · {{ $mine['room']['name'] }}@endif · {{ $mine['reserved'] > 1 ? $mine['reserved'].' seats' : 'your seat' }}@if ($cancelled($mine)) <span class="badge text-bg-danger">Cancelled</span>@endif</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($picked)
            {{-- One session's reserve or cancel form (form schemas event-agenda-session-reserve[-one], event-agenda-session-unreserve). --}}
            <div class="border rounded p-3 bg-body-tertiary" id="schedule-action">
                <div class="small fw-semibold mb-2">{{ $pickedReserve ? 'Reserve at' : 'Give back your seat at' }} {{ $picked['title'] }}</div>
                @if ($pickedReserve)
                    @php($withGuests = ($picked['max_seats'] ?? 1) > 1)
                    @include('userinterface::components.form', [
                        'id' => $withGuests ? \Iquesters\Event\Support\ScheduleForms::RESERVE : \Iquesters\Event\Support\ScheduleForms::RESERVE_ONE,
                        'entity_uid' => $picked['uid'],
                        'formData' => json_encode($withGuests ? ['seats' => max(1, $picked['reserved'] ?: 1)] : []),
                    ])
                    @if ($withGuests)<div class="small text-muted mt-1">Up to {{ $picked['max_seats'] }}: you and your guests.</div>@endif
                @else
                    @include('userinterface::components.form', ['id' => \Iquesters\Event\Support\ScheduleForms::UNRESERVE, 'entity_uid' => $picked['uid'], 'formData' => ''])
                @endif
                <a href="{{ url()->current() }}#schedule" class="small">Not now</a>
            </div>
        @endif

        @if ($small->isNotEmpty())
            <div data-agenda-small @class(['d-none' => $whole])>
                @foreach ($small as $s)
                    <div class="border-top py-2 {{ $s['over'] ? 'opacity-75' : '' }}">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <div>
                                <span class="small text-muted me-1">@if (! $onFirstDay->contains($s['uid'])){{ $T::show($s['starts_at'], 'day') }}, @endif{{ $time($s) }}</span>
                                <strong>{{ $s['title'] }}</strong>
                            </div>
                            @if ($t = $tag($s))<span class="badge align-self-start {{ $t[1] }}">{{ $t[0] }}</span>@endif
                        </div>
                        @if ($s['room'])<div class="small text-muted"><i class="fas fa-fw fa-location-dot"></i> {{ $s['room']['name'] }}</div>@endif
                    </div>
                @endforeach
                <button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-agenda-more>View more</button>
            </div>
        @endif

        <div data-agenda-all @class(['d-grid gap-3', 'd-none' => ! $whole])>
        @php($firstOpen = collect($S['days'])->search(fn ($d) => \Illuminate\Support\Carbon::parse($d['ends_at'] ?? $d['starts_at'])->isFuture()) ?: 0)
        @if (count($S['days']) > 1)
            <ul class="nav nav-pills small gap-1" role="tablist">
                @foreach ($S['days'] as $i => $day)
                    <li class="nav-item" role="presentation">
                        <button class="nav-link py-1 px-2 {{ $i === $firstOpen ? 'active' : '' }}" data-agenda-day="day-{{ $day['uid'] }}" type="button" role="tab" aria-controls="day-{{ $day['uid'] }}" aria-selected="{{ $i === $firstOpen ? 'true' : 'false' }}">
                            {{ $day['label'] }} <span class="opacity-75">· {{ $T::show($day['starts_at'], 'short') }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif

        <div>
            @foreach ($S['days'] as $i => $day)
                <div @class(['d-none' => $i !== $firstOpen]) id="day-{{ $day['uid'] }}" role="tabpanel">
                    <div class="small text-muted mb-2">
                        {{ $T::show($day['starts_at'], 'day') }} · {{ $T::show($day['starts_at'], 'time') }}@if ($day['ends_at']) – {{ $T::show($day['ends_at'], 'time') }}@endif
                        @if ($day['coming'] === false) · <span class="text-warning-emphasis">You're not coming this day</span>@endif
                    </div>
                    @forelse ($day['sessions'] as $s)
                        <div class="border-top py-2 d-grid gap-1 {{ $s['over'] ? 'opacity-75' : '' }}">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <div>
                                    <span class="small text-muted me-1">{{ $time($s) }}</span>
                                    <strong>{{ $s['title'] }}</strong>
                                </div>
                                <div class="d-flex flex-wrap gap-1 align-self-start">
                                    @if ($cancelled($s))
                                    @elseif ($s['reserved'] > 0)
                                        <span class="badge text-bg-success">{{ $s['reserved'] > 1 ? $s['reserved'].' seats reserved' : 'Seat reserved' }}</span>
                                    @elseif ($s['limited'])
                                        <span class="badge {{ $s['full'] ? 'text-bg-danger' : 'text-bg-light border' }}">{{ $s['full'] ? 'Full' : $s['seats_left'].' of '.$s['capacity'].' seats left' }}</span>
                                    @endif
                                    @if ($t = $tag($s))<span class="badge {{ $t[1] }}">{{ $t[0] }}</span>@endif
                                </div>
                            </div>
                            @if ($s['room'] || $s['speakers'])
                                <div class="small text-muted">
                                    @if ($s['room'])<i class="fas fa-fw fa-location-dot"></i> {{ $s['room']['name'] }}@if ($s['room']['note']) ({{ $s['room']['note'] }})@endif @endif
                                    @if ($s['speakers'])<span class="ms-2"><i class="fas fa-fw fa-microphone"></i> {{ implode(', ', $s['speakers']) }}</span>@endif
                                </div>
                            @endif
                            @if ($s['description'])<div class="small">{{ $s['description'] }}</div>@endif
                            <div class="d-flex flex-wrap gap-2 small">
                                @if ($cancelled($s))
                                @elseif ($s['online_url'])
                                    <a href="{{ $s['online_url'] }}" target="_blank" rel="noopener"><i class="fas fa-fw fa-video"></i> Join online</a>
                                @elseif ($s['has_online'])
                                    <span class="text-muted"><i class="fas fa-fw fa-video"></i> Online too: the link is for {{ $ticket }} holders</span>
                                @endif
                                @if ($interactive && $s['limited'] && ! $s['over'])
                                    @if ($S['may_reserve'])
                                        @if ($s['reserved'] > 0)
                                            @if ($s['max_seats'] > 1)<a href="?reserve={{ $s['uid'] }}#schedule-action">Change seats</a>@endif
                                            <a href="?unreserve={{ $s['uid'] }}#schedule-action" class="text-danger">Cancel my seat</a>
                                        @elseif (! $s['full'])
                                            <a href="?reserve={{ $s['uid'] }}#schedule-action" class="fw-semibold"><i class="fas fa-fw fa-chair"></i> Reserve a seat</a>
                                        @endif
                                    @else
                                        <span class="text-muted">Seats can be reserved once your {{ $ticket }} is confirmed.</span>
                                    @endif
                                @elseif (! $interactive && $s['limited'] && ! $s['over'] && ! $s['full'])
                                    <span class="text-muted">Limited seats: {{ $ticket }} holders reserve one for free.</span>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="small text-muted">No sessions on this day yet.</div>
                    @endforelse
                </div>
            @endforeach
        </div>
        </div>
    </div>
</div>
{{-- View more, and a tab for each day. Its own script: the public page has no Bootstrap script. --}}
<script>
    (() => {
        const agenda = document.querySelector('[data-agenda]');
        const more = () => {
            agenda.querySelector('[data-agenda-small]')?.classList.add('d-none');
            agenda.querySelector('[data-agenda-all]').classList.remove('d-none');
        };
        agenda.querySelector('[data-agenda-more]')?.addEventListener('click', more);
        // Back from reserving a seat (#schedule): all of it.
        if (location.hash === '#schedule') more();
        const tabs = [...agenda.querySelectorAll('[data-agenda-day]')];
        tabs.forEach((tab) => tab.addEventListener('click', () => tabs.forEach((other) => {
            const on = other === tab;
            other.classList.toggle('active', on);
            other.setAttribute('aria-selected', String(on));
            document.getElementById(other.dataset.agendaDay).classList.toggle('d-none', !on);
        })));
    })();
</script>
@endif
