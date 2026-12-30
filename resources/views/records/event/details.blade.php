{{--
    Record component "event.details": an event opened in Manage events (the view mode of the form
    event-details; Edit shows the form). When and where, the menus to its other pages, its numbers in
    colour, then its sections. Filled in the browser from /events/manage/data/{uid} (Support\EventCard;
    see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@use('Iquesters\Event\Support\EventWords')
@php
    $text = fn (string $path, ?string $skeleton = null, string $fallback = '') => ['type' => 'text', 'paths' => [$path], 'fallback' => $fallback] + ($skeleton === null ? [] : ['skeleton' => $skeleton]);
    $when = fn (string $path, string $template) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'template' => $template, 'fallback_template' => ''];

    $ticket = '<div class="d-flex justify-content-between gap-3 px-3 py-2 border-top"><div style="min-width: 0;"><div class="fw-semibold text-break">__NAME__</div><div class="text-muted text-break">__NOTE__</div>__EARLY_NOTE__</div>'
        .'<div class="text-end text-nowrap"><div class="fw-semibold">__PRICE__</div>__EARLY__</div></div>';
    $session = '<div class="px-3 py-2 border-top"><div class="fw-semibold text-break">__NAME__</div><div class="d-flex flex-wrap column-gap-3 text-muted"><span>__TIME__</span><span>__WHERE__</span><span>__FIXED__</span></div></div>';

    $bindings = [
        '__TITLE__' => $text('title', '12rem', '—'),
        '__PICTURE__' => RecordParts::picture(['cover_url'], ['title'], ['theme'], 72),
        '__STATUS__' => RecordParts::status(),
        '__VISIBILITY__' => RecordParts::badge(['visibility_label']),
        '__WHEN__' => RecordParts::text('calendar', ['when_label', 'when'], '14rem'),
        '__PLACE__' => RecordParts::text('location-dot', ['place_label'], '9rem'),
        '__ADDRESS__' => [
            'type' => 'template', 'condition' => 'map', 'skeleton' => false,
            'fields' => ['address' => ['paths' => ['address_label']], 'map' => ['paths' => ['map_url']]],
            'template' => '<div class="text-break" style="padding-left: calc(1.25em + .25rem);">__ADDRESS__ <a class="text-nowrap text-decoration-none" href="__MAP__" target="_blank" rel="noopener"><i class="fas fa-map" aria-hidden="true"></i> Map</a></div>',
            'fallback_template' => '<div class="text-break" style="padding-left: calc(1.25em + .25rem);">__ADDRESS__</div>',
        ],
        '__ONLINE__' => $when('online_url', '<div class="text-break"><a class="text-decoration-none" href="__VALUE__" target="_blank" rel="noopener"><i class="fas fa-fw fa-video me-1" aria-hidden="true"></i>Link to join online</a></div>'),
        '__MENUS__' => ['type' => 'html', 'url' => '/events/manage/{uid}/links'],
        '__BOOKED__' => [
            'type' => 'template', 'condition' => 'url', 'fallback_template' => '',
            'fields' => ['url' => ['paths' => ['booking_url']], 'label' => ['paths' => ['registered_label']]],
            'template' => '<div class="alert alert-info mb-0 py-2"><i class="fas fa-fw fa-arrow-up-right-from-square me-1" aria-hidden="true"></i>__LABEL__ <a class="text-break" href="__URL__" target="_blank" rel="noopener">__URL__</a></div>',
        ],
        '__PEOPLE__' => RecordParts::stat('users', ['people_title'], ['people_label']),
        '__PLACES__' => RecordParts::stat('chair', 'Places', ['places_label'], 'info'),
        '__REGISTRATION__' => RecordParts::stat('clipboard-check', 'Registration', ['registration_label'], ['registration_tone'], big: false),
        '__TICKETS__' => [
            'type' => 'list', 'paths' => ['tickets_list'], 'fallback_template' => '',
            'template' => RecordParts::section('ticket', EventWords::t('Tickets'), '__ITEMS__', ['tone' => 'primary', 'flush' => true]),
            'item' => ['html' => $ticket, 'bindings' => [
                '__NAME__' => $text('name', '8rem', '—'),
                '__NOTE__' => $text('note', '11rem'),
                '__PRICE__' => $text('price_label', '3rem'),
                '__EARLY__' => $when('early_label', '<div class="text-muted"><i class="fas fa-tag me-1 opacity-75" aria-hidden="true"></i>__VALUE__</div>'),
                '__EARLY_NOTE__' => $when('early_note', '<div class="text-muted">Early bird __VALUE__</div>'),
            ]],
        ],
        '__AGENDA__' => [
            'type' => 'list', 'paths' => ['agenda_list'], 'fallback_template' => '', 'skeleton' => false,
            'template' => RecordParts::section('calendar-days', 'Agenda', '__ITEMS__', ['note' => '__AGENDA_COUNT__', 'flush' => true, 'fold' => true]),
            'item' => ['html' => $session, 'bindings' => [
                '__NAME__' => $text('title', null, '—'),
                '__TIME__' => RecordParts::text('clock', ['when']),
                '__WHERE__' => RecordParts::text('location-dot', ['where']),
                '__FIXED__' => RecordParts::text('thumbtack', ['fixed_label']),
            ]],
        ],
        '__AGENDA_COUNT__' => $text('agenda_label'),
        '__ABOUT__' => $when('description', RecordParts::section('file-lines', 'About', '<div class="text-break" style="white-space: pre-line;">__VALUE__</div>')),
        '__EXTRAS__' => [
            'type' => 'list', 'paths' => ['extras'], 'fallback_template' => '', 'skeleton' => false,
            'template' => RecordParts::section('puzzle-piece', 'Features', '<div class="d-flex flex-wrap gap-1">__ITEMS__</div>'),
            'item' => ['html' => '__NAME__', 'bindings' => ['__NAME__' => RecordParts::badge(['value'], 'check')]],
        ],
        '__INFO__' => RecordParts::rows([
            ['building', 'Organisation', ['organisation']],
            ['shapes', 'Type', ['type']],
            ['location-dot', 'How people attend', ['where_label']],
            ['building-columns', 'Saved venue', ['saved_venue_label']],
            ['chair', 'Set up as', ['venue_arrangement']],
            ['hand-pointer', 'Button text', ['button_label']],
            ['tag', 'Price text', ['price_text']],
            ['utensils', 'Food', ['meal_label']],
            ['child', 'Children', ['child_label']],
            ['door-open', 'First day to register', ['opens_label']],
            ['door-closed', 'Last day to register', ['closes_label']],
            ['palette', 'Colour', ['theme']],
        ]),
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__TITLE__" picture="__PICTURE__">
        <div class="fw-semibold text-body">__WHEN__</div>
        <div>__PLACE__</div>
        __ADDRESS__ __ONLINE__
        <x-slot:badge>__STATUS__ __VISIBILITY__</x-slot:badge>
    </x-userinterface::record-header>

    __MENUS__

    __BOOKED__

    <div class="d-flex flex-wrap gap-2">__PEOPLE__ __PLACES__ __REGISTRATION__</div>

    __TICKETS__

    __AGENDA__

    __ABOUT__

    __EXTRAS__

    <x-userinterface::record-section icon="circle-info" title="Details" flush>__INFO__</x-userinterface::record-section>
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
