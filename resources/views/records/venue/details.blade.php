{{--
    Record component "venue.details": a venue opened from the Venues list (the view mode of its form;
    Edit opens the venue's own page). Where it is, how many it holds, its zones, and the seat plan,
    which the module draws itself. Filled in the browser from /events/manage/venues/data/{uid}
    (Support\VenueCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $text = fn (string $path, string|false|null $skeleton = null, string $fallback = '') => ['type' => 'text', 'paths' => [$path], 'fallback' => $fallback] + ($skeleton === null ? [] : ['skeleton' => $skeleton]);
    $when = fn (string $path, string $template) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'template' => $template, 'fallback_template' => ''];

    $zone = '<div class="d-flex align-items-center gap-3 px-3 py-2 border-top">'
        .'<span class="d-flex align-items-center justify-content-center flex-shrink-0 rounded-circle bg-body-secondary" style="width: 2.25rem; height: 2.25rem;"><i class="fas fa-__ICON__" aria-hidden="true"></i></span>'
        .'<div class="flex-grow-1" style="min-width: 0;"><div class="fw-semibold text-break">__NAME__</div><div class="text-muted text-break">__NOTE__</div>__SEATS__</div><div class="fw-semibold text-nowrap">__SIZE__</div></div>';
    $line = '<div class="d-flex flex-column flex-sm-row column-gap-2"><span class="text-muted" style="min-width: 11rem;">__LABEL__</span><span class="text-break" style="white-space: pre-line;">__VALUE__</span></div>';

    $bindings = [
        '__NAME__' => $text('name', '12rem', '—'),
        '__STATUS__' => RecordParts::status(),
        '__PLACE__' => RecordParts::text('location-dot', ['place_label'], '12rem'),
        '__MAP__' => $when('maps_url', '<div><a class="text-decoration-none" href="__VALUE__" target="_blank" rel="noopener"><i class="fas fa-fw fa-map me-1" aria-hidden="true"></i>Map</a></div>'),
        '__ORGANISATION__' => RecordParts::text('building', ['organisation'], '9rem'),
        '__HOLDS__' => RecordParts::stat('users', 'Holds', ['capacity_label'], 'primary', false),
        '__ZONES__' => RecordParts::stat('chair', 'Zones', ['zones_total'], 'info'),
        '__WAYS__' => RecordParts::stat('shapes', 'Arrangements', ['arrangements_label'], 'secondary'),
        '__ZONES_LIST__' => ['type' => 'list', 'paths' => ['arrangements_list'], 'fallback_template' => '',
            'template' => RecordParts::section('chair', 'Zones', '__ITEMS__', ['tone' => 'primary', 'flush' => true]),
            'item' => ['html' => '__TITLE____ZONE_ROWS__', 'bindings' => [
                '__TITLE__' => ['type' => 'template', 'condition' => 'title', 'fallback_template' => '',
                    'fields' => ['title' => ['paths' => ['title']], 'holds' => ['paths' => ['holds']]],
                    'template' => '<div class="d-flex justify-content-between gap-3 px-3 py-2 border-top bg-body-tertiary fw-semibold"><span class="text-break">__TITLE__</span><span class="text-nowrap">__HOLDS__</span></div>'],
                '__ZONE_ROWS__' => ['type' => 'list', 'paths' => ['zones'], 'template' => '__ITEMS__', 'fallback_template' => '',
                    'item' => ['html' => $zone, 'bindings' => [
                        '__ICON__' => $text('icon', false, 'chair'),
                        '__NAME__' => $text('name', '8rem', '—'),
                        '__NOTE__' => $text('note', '11rem'),
                        '__SIZE__' => $text('size_label', '2rem'),
                        '__SEATS__' => ['type' => 'list', 'paths' => ['seats'], 'fallback_template' => '', 'skeleton' => false,
                            'template' => RecordParts::more('Seats', '__ITEMS__'),
                            'item' => ['html' => $line, 'bindings' => ['__LABEL__' => $text('label'), '__VALUE__' => $text('value')]]],
                    ]]],
            ]]],
        '__PLAN__' => ['type' => 'html', 'url' => '/events/manage/venues/{uid}/plan', 'template' => RecordParts::section('map', 'Seat plan', '__HTML__')],
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__NAME__">
        <div>__PLACE__</div>
        __MAP__
        <div>__ORGANISATION__</div>
    </x-userinterface::record-header>

    <div class="d-flex flex-wrap gap-2">__HOLDS__ __ZONES__ __WAYS__</div>

    __ZONES_LIST__

    __PLAN__
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
