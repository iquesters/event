{{--
    Record component "feedback_response.summary": one row of a form's Responses. Who gave it with its
    status badge (finished or not), registered or guest, and when. Filled in the browser from the row
    (Support\FeedbackCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '9rem'],
        '__STATUS__' => RecordParts::status(),
        '__EMAIL__' => RecordParts::text('envelope', ['email'], '10rem'),
        '__WHO__' => RecordParts::text('user', ['who_label'], '5rem'),
        '__WHEN__' => RecordParts::text('clock', ['sent_at'], '7rem'),
    ];
@endphp
<x-userinterface::record-summary title="__NAME__">
    <div class="text-truncate">__EMAIL__</div>
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__WHO__</span>
        <span class="text-nowrap">__WHEN__</span>
    </div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
