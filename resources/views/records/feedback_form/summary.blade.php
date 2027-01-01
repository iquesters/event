{{--
    Record component "feedback_form.summary": one row of an event's Feedback forms. Its name with its
    status badge, and how many answered. Filled in the browser from the row (Support\FeedbackCard;
    see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['title'], 'fallback' => '—', 'skeleton' => '9rem'],
        '__STATUS__' => RecordParts::status(),
        '__FINISHED__' => RecordParts::text('circle-check', ['finished_note'], '6rem'),
        '__UNFINISHED__' => RecordParts::text('circle-half-stroke', ['unfinished_note'], '6rem'),
    ];
@endphp
<x-userinterface::record-summary title="__NAME__">
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__FINISHED__</span>
        <span class="text-nowrap">__UNFINISHED__</span>
    </div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
