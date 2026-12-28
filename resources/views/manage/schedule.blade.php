@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Days and sessions', $event->title]))

@section('content')
{{--
    Agenda (feature pack): the event's days (made from its dates), its rooms and its sessions.
    Generic tables event-days, event-rooms, event-agenda-sessions (this event's rows); a row opens its form.
--}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('events.manage.edit', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> {{ $event->title }}</a>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('events.manage.agenda', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-stopwatch"></i> Run the agenda</a>
            @if ($event->status !== 'draft')
                <a href="{{ \Iquesters\Event\Support\AgendaLinkRules::url($event) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-tv"></i> Agenda screen</a>
            @endif
            <a href="{{ route('events.manage.check-in', $event->uid) }}" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-qrcode"></i> Check-in</a>
        </div>
    </div>

    <div>
        <h5 class="fs-6 mb-1">Days and sessions</h5>
        <p class="small text-muted mb-0">One {{ \Iquesters\Event\Support\EventWords::t('ticket') }} is for every day and every session. A session with a seat limit (a workshop) is reserved first, for free; people see the agenda on the event page and in the app.</p>
    </div>

    {{-- Days --}}
    <section class="d-grid gap-2" style="grid-template-columns: minmax(0, 1fr);" id="days">
        <div>
            <h6 class="fs-6 mb-0">Days</h6>
            <p class="small text-muted mb-0">Made from the event's dates; change the dates on the event and the days follow. Open a day to rename it, give it its own hours or a limit of people.</p>
        </div>
        @if ($days > 1)
            {{-- Form schema event-schedule: ask which days people come. --}}
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    @include('userinterface::components.form', ['id' => $settingsFormId, 'entity_uid' => $event->uid, 'formData' => json_encode(['ask_days' => (bool) $event->ask_days])])
                </div>
            </div>
        @endif
        @if ($tables['days'][0])
            <div class="d-flex flex-column" style="height: 40vh; min-height: 340px;">
                @include('userinterface::components.table', ['table_schema' => $tables['days'][0], 'dataUrl' => $tables['days'][1], 'create' => null])
            </div>
        @endif
    </section>

    {{-- Rooms --}}
    <section class="d-grid gap-2" style="grid-template-columns: minmax(0, 1fr);" id="rooms">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="fs-6 mb-0">Rooms</h6>
                <p class="small text-muted mb-0">Halls and rooms sessions happen in.</p>
            </div>
            <a href="#add-room" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-room"><i class="fas fa-fw fa-plus"></i> Add a room</a>
        </div>
        <div class="collapse" id="add-room">
            <div class="card border-0 shadow-sm"><div class="card-body">
                @include('userinterface::components.form', ['id' => $roomFormId, 'entity_uid' => $event->uid, 'formData' => ''])
            </div></div>
        </div>
        @if ($tables['rooms'][0])
            <div class="d-flex flex-column" style="height: 40vh; min-height: 320px;">
                @include('userinterface::components.table', ['table_schema' => $tables['rooms'][0], 'dataUrl' => $tables['rooms'][1], 'create' => null])
            </div>
        @endif
    </section>

    {{-- Sessions --}}
    <section class="d-grid gap-2" style="grid-template-columns: minmax(0, 1fr);" id="sessions">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="fs-6 mb-0">Sessions</h6>
                <p class="small text-muted mb-0">Talks, workshops, matches: each on a day of the event, in a room, with its speakers.</p>
            </div>
            <a href="#add-session" class="btn btn-sm btn-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-session"><i class="fas fa-fw fa-plus"></i> Add a session</a>
        </div>
        <div class="collapse" id="add-session">
            <div class="card border-0 shadow-sm"><div class="card-body">
                @include('userinterface::components.form', ['id' => $sessionFormId, 'entity_uid' => $event->uid, 'formData' => json_encode(['starts_at' => $event->inputTime('starts_at')])])
            </div></div>
        </div>
        @if ($tables['sessions'][0])
            <div class="d-flex flex-column" style="height: 60vh; min-height: 320px;">
                @include('userinterface::components.table', ['table_schema' => $tables['sessions'][0], 'dataUrl' => $tables['sessions'][1], 'create' => null])
            </div>
        @endif
    </section>
</div>
@endsection
