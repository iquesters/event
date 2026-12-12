{{--
    Schedule (feature pack): the event's days as tabs, each with its sessions in time order.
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
    $time = fn (array $s) => $T::show($s['starts_at'], 'time').($s['ends_at'] ? ' – '.$T::show($s['ends_at'], 'time') : '');
@endphp
@if ($S && count($S['days']))
<div class="card border-0 shadow-sm mt-3" id="schedule">
    <div class="card-body d-grid gap-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fs-6 mb-0"><i class="fas fa-fw fa-calendar-days"></i> Schedule</h6>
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
                <div class="small fw-semibold mb-1">My schedule</div>
                <ul class="list-unstyled small mb-0 d-grid gap-1">
                    @foreach ($mySchedule as $mine)
                        <li><i class="fas fa-fw fa-chair text-primary"></i> {{ $mine['day'] }}, {{ $time($mine) }} · <strong>{{ $mine['title'] }}</strong>@if ($mine['room']) · {{ $mine['room']['name'] }}@endif · {{ $mine['reserved'] > 1 ? $mine['reserved'].' seats' : 'your seat' }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($picked)
            {{-- One session's reserve or cancel form (form schemas event-session-reserve[-one], event-session-unreserve). --}}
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

        @php($firstOpen = collect($S['days'])->search(fn ($d) => \Illuminate\Support\Carbon::parse($d['ends_at'] ?? $d['starts_at'])->isFuture()) ?: 0)
        @if (count($S['days']) > 1)
            <ul class="nav nav-pills small gap-1" role="tablist">
                @foreach ($S['days'] as $i => $day)
                    <li class="nav-item" role="presentation">
                        <button class="nav-link py-1 px-2 {{ $i === $firstOpen ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#day-{{ $day['uid'] }}" type="button" role="tab" aria-controls="day-{{ $day['uid'] }}" aria-selected="{{ $i === $firstOpen ? 'true' : 'false' }}">
                            {{ $day['label'] }} <span class="opacity-75">· {{ $T::show($day['starts_at'], 'short') }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="tab-content">
            @foreach ($S['days'] as $i => $day)
                <div class="tab-pane fade {{ $i === $firstOpen ? 'show active' : '' }}" id="day-{{ $day['uid'] }}" role="tabpanel">
                    <div class="small text-muted mb-2">
                        {{ $T::show($day['starts_at'], 'day') }} · {{ $T::show($day['starts_at'], 'time') }}@if ($day['ends_at']) – {{ $T::show($day['ends_at'], 'time') }}@endif
                        @if ($day['coming'] === false) · <span class="text-warning-emphasis">You're not coming this day</span>@endif
                    </div>
                    @forelse ($day['sessions'] as $s)
                        <div class="border-top py-2 d-grid gap-1 {{ $s['over'] ? 'opacity-75' : '' }}">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <div>
                                    <span class="small text-muted text-nowrap me-1">{{ $time($s) }}</span>
                                    <strong>{{ $s['title'] }}</strong>
                                </div>
                                @if ($s['reserved'] > 0)
                                    <span class="badge text-bg-success align-self-start">{{ $s['reserved'] > 1 ? $s['reserved'].' seats reserved' : 'Seat reserved' }}</span>
                                @elseif ($s['limited'])
                                    <span class="badge align-self-start {{ $s['full'] ? 'text-bg-danger' : 'text-bg-light border' }}">{{ $s['full'] ? 'Full' : $s['seats_left'].' of '.$s['capacity'].' seats left' }}</span>
                                @endif
                            </div>
                            @if ($s['room'] || $s['speakers'])
                                <div class="small text-muted">
                                    @if ($s['room'])<i class="fas fa-fw fa-location-dot"></i> {{ $s['room']['name'] }}@if ($s['room']['note']) ({{ $s['room']['note'] }})@endif @endif
                                    @if ($s['speakers'])<span class="ms-2"><i class="fas fa-fw fa-microphone"></i> {{ implode(', ', $s['speakers']) }}</span>@endif
                                </div>
                            @endif
                            @if ($s['description'])<div class="small">{{ $s['description'] }}</div>@endif
                            <div class="d-flex flex-wrap gap-2 small">
                                @if ($s['online_url'])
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
@endif
