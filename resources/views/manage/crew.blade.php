@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Crew', $event->title]))

@section('content')
{{-- An event's crew: their link, the form event-crew-add, and the generic table event-crew (a row opens event-crew-edit). --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('events.manage.edit', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> {{ $event->title }}</a>
        @if ($addFormId)
            <a href="#add-crew" class="btn btn-sm btn-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-crew"><i class="fas fa-fw fa-plus"></i> Add crew</a>
        @endif
    </div>

    <div>
        <h5 class="fs-6 mb-1">Crew</h5>
        <p class="small text-muted mb-0">People who help at this event. Each one does only what you tick for them, only here, and until the event is over.</p>
    </div>

    @if ($addFormId)
        {{-- Form schema event-crew-add ({uid} = the event). --}}
        <div class="collapse" id="add-crew">
            <div class="card border-0 shadow-sm"><div class="card-body">
                @include('userinterface::components.form', ['id' => $addFormId, 'entity_uid' => $event->uid, 'formData' => ''])
            </div></div>
        </div>
    @endif

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <label for="crew-url" class="fs-6 fw-semibold mb-1">Their link</label>
            <p class="small text-muted mb-2">The invitation has it. It opens only for someone in the crew, after they sign in.</p>
            <div class="input-group input-group-sm">
                <input type="text" class="form-control font-monospace" id="crew-url" value="{{ $link }}" readonly>
                <button type="button" class="btn btn-outline-secondary" id="copy-crew-url"><i class="fas fa-fw fa-copy"></i> Copy link</button>
                <a href="{{ $link }}" target="_blank" rel="noopener" class="btn btn-outline-secondary"><i class="fas fa-fw fa-arrow-up-right-from-square"></i> Open</a>
            </div>
        </div>
    </div>

    @if ($table)
        <div class="d-flex flex-column" style="height: 60vh; min-height: 380px;">
            @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
        </div>
    @endif
</div>
<script>
    document.getElementById('copy-crew-url')?.addEventListener('click', async (e) => {
        const button = e.currentTarget, input = document.getElementById('crew-url');
        try { await navigator.clipboard.writeText(input.value); } catch (err) { input.select(); document.execCommand('copy'); }
        button.innerHTML = '<i class="fas fa-fw fa-check"></i> Copied';
    });
</script>
@endsection
