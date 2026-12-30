{{--
    Record component "event.summary": one row of Manage events. Its cover (or its initials in the
    event's colour), its title and a coloured status badge, when and where, how many registered.
    Filled in the browser from the row (Support\EventCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__TITLE__' => ['type' => 'text', 'paths' => ['title'], 'fallback' => '—', 'skeleton' => '9rem'],
        '__PICTURE__' => RecordParts::picture(['cover_url'], ['title'], ['theme']),
        '__STATUS__' => RecordParts::status(),
        '__WHEN__' => RecordParts::text('calendar', ['when'], '8rem'),
        '__PLACE__' => RecordParts::text('location-dot', ['place_label'], '7rem'),
        '__REGISTERED__' => RecordParts::text('users', ['registered_label'], '5rem'),
    ];
@endphp
<x-userinterface::record-summary title="__TITLE__" picture="__PICTURE__">
    <div class="text-truncate">__WHEN__</div>
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__PLACE__</span>
        <span class="text-nowrap">__REGISTERED__</span>
    </div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
