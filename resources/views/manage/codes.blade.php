@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Free passes and codes', $event->title]))

@section('content')
{{-- A paid event's codes. The generic table "event-codes" with this event's rows; a row opens the form event-code. --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    @if (session('success'))<div class="alert alert-success small mb-0">{{ session('success') }}</div>@endif

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('events.manage.edit', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> {{ $event->title }}</a>
        @if ($hasTickets)
            <a href="#add-code" class="btn btn-sm btn-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-code"><i class="fas fa-fw fa-plus"></i> Add a code</a>
        @endif
    </div>

    <div>
        <h5 class="fs-6 mb-1">Free passes and codes</h5>
        <p class="small text-muted mb-0">Send a code to speakers, sponsors or early members. They type it when they register; a free pass confirms them at once, with nothing to pay.</p>
    </div>

    @if ($hasTickets)
        {{-- Form schema event-code-add ({uid} = the event). --}}
        <div class="collapse" id="add-code">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    @include('userinterface::components.form', ['id' => $addFormId, 'entity_uid' => $event->uid, 'formData' => json_encode(['what' => 'free'])])
                </div>
            </div>
        </div>
    @else
        <div class="alert alert-info small mb-0">Add the event's tickets first: a code takes money off them.</div>
    @endif

    @if ($table)
        <div class="d-flex flex-column" style="height: 60vh; min-height: 380px;">
            @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
        </div>
    @endif
</div>
@endsection
