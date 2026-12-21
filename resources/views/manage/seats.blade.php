@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Seats', $event->title]))

@section('content')
{{-- An event's seats at its venue: each zone, its rows, who sits where (hover a seat), what is left. --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    <a href="{{ route('events.manage.attendees', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Attendees of {{ $event->title }}</a>
    <div>
        <h5 class="fs-6 mb-1">Seats at {{ $map['venue']['name'] ?? '' }}</h5>
        <p class="small text-muted mb-0">Seats kept for someone registering go back after {{ $map['hold_minutes'] }} minutes. To keep a seat from everyone (a camera, a pillar), click it on the venue's seat plan under <a href="{{ route('events.manage.venues') }}">Venues</a>.</p>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            @include('event::manage.partials.seat-plan', ['map' => $map])
        </div>
    </div>
</div>
@endsection
