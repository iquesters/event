@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Food', $event->title]))

@section('content')
{{-- The food counter (partials/scan-page, as check-in). A scan is saved at once, then each person's food by a
     slide; the event's admins have Undo, crew don't. Saved through foundation's API (MealScanRules, MealServingRules). --}}
@include('event::partials.scan-page', ['title' => 'Food'])

<script>
(() => {
    const api = @json(url('/api/foundation/v1/entity'));

    const page = scanPage({
        label: 'Give Food',
        read: (code) => passAsk(api + '/store/event_meal_servings?event=' + @json($event->uid), 'POST', { code }),
        save: (row, pass) => passAsk(api + '/store/event_meal_serving_items?scan=' + pass.uid, 'POST', row.send),
        undo: @json($mayUndo) ? (row) => passAsk(api + '/update/event_meal_serving_items/' + row.uid, 'PUT', { undo: true }) : null,
        told: (row) => (row.name ? 'Food given to ' + row.name : row.meal.label + ' food given') + '. Enjoy your meal!',
        already: 'served',
        start: { totals: @json($totals) },
        numbers: ({ totals }) => totals.map((kind) => ({ name: kind.label, done: kind.given, of: kind.booked })),
    });

    // What other counters give meanwhile.
    setInterval(async () => {
        if (document.hidden || page.busy()) return;
        const answer = await passAsk(@json(route('events.crew.food.data', $event->uid)));
        if (answer.ok) page.draw({ totals: answer.data });
    }, 30000);
})();
</script>
@endsection
