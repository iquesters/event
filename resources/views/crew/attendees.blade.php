@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Attendees', $event->title]))

@section('content')
{{-- The crew's small attendee list (generic table event-crew-attendees): no email, mobile or amount. --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    <a href="{{ route('events.crew.show', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Crew</a>
    <div>
        <h1 class="fs-5 mb-0">Attendees</h1>
        <div class="small text-muted">{{ $event->title }}</div>
    </div>
    @if ($table)
        <div class="d-flex flex-column" style="height: 70vh; min-height: 380px;">
            @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
        </div>
    @endif
</div>
@endsection
