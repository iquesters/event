@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make([$venue ? 'Edit '.$venue->name : 'Add a venue', 'Venues']))

@section('content')
{{--
    Add or edit a venue (form schema event-venue), on a page of its own: its zones, and beside
    them (a wide screen) the live seat plan as people will see it. A click on a seat of the plan
    writes it into its zone's "Seats nobody can choose" (or takes it out); Save keeps it.
--}}
<div class="d-grid gap-3 ev-venue-page" style="grid-template-columns: minmax(0, 1fr);">
    <div>
        <a href="{{ route('events.manage.venues') }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Venues</a>
        <h5 class="fs-6 mt-2 mb-1">{{ $venue ? 'Edit '.$venue->name : 'Add a venue' }}</h5>
        <p class="small text-muted mb-0">Draw the venue as zones, front first. The seat plan beside them shows it as people will see it; click a seat there so nobody can choose it.</p>
    </div>
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            @include('userinterface::components.form', [
                'id' => $formId,
                'form_mode' => $venue ? 'edit' : 'create',
                'entity_uid' => $venue?->uid,
                'formData' => json_encode($formData, JSON_UNESCAPED_UNICODE),
            ])
        </div>
    </div>
</div>

<style>
    /* A wide screen: the seat plan stays in view beside the zones while they are typed. */
    @media (min-width: 1200px) {
        .ev-venue-page [id*="-seat_preview-"][id$="-field"] { position: sticky; top: 4.5rem; align-self: flex-start; }
        .ev-venue-page [id*="-seat_preview-"][id$="-field"] .lab-form-preview-body { max-height: calc(100vh - 8rem); overflow: auto; }
    }
</style>
<script>
    // A seat clicked on the live plan: its zone's "Seats nobody can choose" with it added or taken
    // out (worked out by the server, written as an organiser would), then the plan draws again.
    (() => {
        const page = document.querySelector('.ev-venue-page');
        const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
        page.addEventListener('click', async (event) => {
            const seat = event.target.closest('.lab-form-preview-body button.ev-seat[data-row]');
            if (!seat || seat.disabled) return;
            const zone = seat.closest('[data-zone]');
            const index = Number(String(zone?.dataset.zone || '').replace('preview-', ''));
            const card = page.querySelectorAll('[data-repeater-for="zones"] .lab-repeater-row')[index];
            const rows = card?.querySelector('[data-repeater-field="rows"]');
            const blocked = card?.querySelector('[data-repeater-field="blocked"]');
            if (!rows || !blocked) return;
            seat.disabled = true;
            try {
                const response = await fetch(@json(route('events.manage.venues.blocked', [], false)), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() },
                    body: JSON.stringify({ rows: rows.value, blocked: blocked.value, row: seat.dataset.row, number: Number(seat.dataset.n) }),
                });
                const result = await response.json().catch(() => ({}));
                if (!response.ok || !result.success) throw new Error(result.message || 'That seat could not be changed.');
                blocked.value = result.data.text;
                // The form hears it (the plan draws again, the zone's "More" shows the list).
                blocked.dispatchEvent(new Event('input', { bubbles: true }));
                blocked.dispatchEvent(new Event('change', { bubbles: true }));
            } catch (error) {
                window.showSnackbar?.(error.message, 'error') ?? alert(error.message);
            } finally {
                seat.disabled = false;
            }
        });
    })();
</script>
@endsection
