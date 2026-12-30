@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Screen', $event->title]))

@section('content')
{{-- Screens: the screen's address and settings (form schema event-screen), and the
     comments for the live feedback wall (generic table event-wall; a row opens event-wall-post). --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    @if (session('success'))<div class="alert alert-success small mb-0">{{ session('success') }}</div>@endif

    @if ($manages)
        <a href="{{ route('events.manage.edit', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> {{ $event->title }}</a>
    @else
        <a href="{{ route('events.crew.show', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Crew</a>
    @endif

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <h5 class="fs-6 mb-1">Screen for the hall</h5>
            <p class="small text-muted mb-2">Open this address on the computer or TV at the event. Anyone with it can see the screen, so share it only with the people running the hall.</p>
            <div class="input-group input-group-sm">
                <input type="text" class="form-control font-monospace" id="screen-url" value="{{ $screenUrl }}" readonly aria-label="The screen's address">
                <button type="button" class="btn btn-outline-secondary" id="copy-screen-url"><i class="fas fa-fw fa-copy"></i> Copy</button>
                <a href="{{ $screenUrl }}" target="_blank" rel="noopener" class="btn btn-primary"><i class="fas fa-fw fa-display"></i> Open screen</a>
            </div>
            @if (! $event->feedback_enabled)
                <p class="small text-warning-emphasis mt-2 mb-0"><i class="fas fa-fw fa-circle-info"></i> Feedback is off for this event: turn it on (event details) for the feedback wall and the QR code.</p>
            @endif
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            @include('userinterface::components.form', [
                'id' => $formId,
                'entity_uid' => $event->uid,
                'formData' => json_encode($formData, JSON_UNESCAPED_UNICODE),
            ])
        </div>
    </div>

    <div>
        <h5 class="fs-6 mb-1">Feedback wall</h5>
        <p class="small text-muted mb-0">
            Comments people chose to show on the screen.
            @if ($waiting > 0)<strong id="wall-waiting"><span>{{ $waiting }}</span> waiting for your approval</strong>@endif
        </p>
    </div>
    @if ($table)
        <div class="d-flex flex-column" style="height: 60vh; min-height: 380px;">
            @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
        </div>
    @endif
</div>
<script>
    // Show or Hide in the list: one fewer is waiting.
    document.addEventListener('lab-table:row-action', (e) => {
        const waiting = document.getElementById('wall-waiting'), number = waiting?.querySelector('span');
        if (! number || e.detail.before.wall_status !== '{{ \Iquesters\Event\Support\EventScreens::WAITING }}') return;
        number.textContent = Math.max(0, Number(number.textContent) - 1);
        waiting.hidden = number.textContent === '0';
    });
    document.getElementById('copy-screen-url')?.addEventListener('click', async (e) => {
        const input = document.getElementById('screen-url');
        try { await navigator.clipboard.writeText(input.value); } catch (err) { input.select(); document.execCommand('copy'); }
        e.currentTarget.innerHTML = '<i class="fas fa-fw fa-check"></i> Copied';
    });
</script>
@endsection
