@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Check-in', $event->title]))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('Check people in at the entrance'))

@section('content')
{{-- Check-in at the entrance (partials/scan-page). Everyone on the pass is shown, each checked in by a
     slide; the event's admins have Undo, crew don't. Saved through foundation's API (CheckInRules). --}}
@include('event::partials.scan-page', ['title' => 'Check-in'])

<script>
(() => {
    const at = @json($at);
    const save = (row, pass, more = {}) => passAsk(@json(url('/api/foundation/v1/business-entity/update/event-check-in')) + '/' + pass.uid, 'PUT', { ...row.send, at, ...more });

    scanPage({
        label: 'Check In',
        read: (code) => passAsk(@json(route('events.manage.check-in.pass', $event->uid)), 'POST', { code, at }),
        save: (row, pass) => save(row, pass),
        undo: @json($manages) ? (row, pass) => save(row, pass, { undo: true }) : null,
        told: (row) => row.name + ' is checked in. Welcome!',
        already: 'checked in',
        start: { counts: @json($counts) },
        numbers: ({ counts }) => [{ name: 'checked in', done: counts.checked_in, of: counts.expected }],
    });

    // Left open overnight: "Today" is another day's entrance now.
    const day = new Date().toDateString();
    document.addEventListener('visibilitychange', () => { if (!document.hidden && new Date().toDateString() !== day) location.reload(); });
})();
</script>
@endsection
