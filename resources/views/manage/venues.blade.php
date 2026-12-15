@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Venues']))

@section('content')
{{-- Saved venues: the generic table "event-venues"; a row opens the form event-venue. --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    @if (session('success'))<div class="alert alert-success small mb-0">{{ session('success') }}</div>@endif

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="fs-6 mb-1">Venues</h5>
            <p class="small text-muted mb-0">Places you hold events at, with their zones and seats. An event with "Venue and seating" uses one: people choose their seats, and see their zone and entrance on their {{ \Iquesters\Event\Support\EventWords::t('ticket') }}.</p>
        </div>
        <a href="#add-venue" class="btn btn-sm btn-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-venue"><i class="fas fa-fw fa-plus"></i> Add a venue</a>
    </div>

    {{-- Form schema event-venue. --}}
    <div class="collapse" id="add-venue">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                @include('userinterface::components.form', ['id' => $formId, 'form_mode' => 'create', 'formData' => json_encode(['status' => 'active', 'zones' => [['kind' => 'numbered']]])])
            </div>
        </div>
    </div>

    @if ($table)
        <div class="d-flex flex-column" style="height: 60vh; min-height: 380px;">
            @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
        </div>
    @endif
</div>
@endsection
