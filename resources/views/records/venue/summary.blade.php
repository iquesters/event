{{--
    Record component "venue.summary": one row of the Venues list. The name with its status badge, where
    it is, how many people it holds and its zones. Filled in the browser from the row (Support\VenueCard;
    see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '9rem'],
        '__STATUS__' => RecordParts::status(),
        '__PLACE__' => RecordParts::text('location-dot', ['place_label'], '10rem'),
        '__HOLDS__' => RecordParts::text('users', ['capacity_label'], '6rem'),
        '__ZONES__' => RecordParts::text('chair', ['zones_count_label'], '4rem'),
    ];
@endphp
<x-userinterface::record-summary title="__NAME__">
    <div class="text-truncate">__PLACE__</div>
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__HOLDS__</span>
        <span class="text-nowrap">__ZONES__</span>
    </div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
