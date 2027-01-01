{{--
    Record component "feedback_response.details": a feedback opened from a form's Responses (the view
    mode of the form event-feedback-response). Who gave it and the answers; the IP address and browser
    only for a super admin. Filled in the browser from /events/manage/feedback/responses/data/{uid}
    (Support\FeedbackCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $text = fn (string $path, string $skeleton, string $fallback = '') => ['type' => 'text', 'paths' => [$path], 'fallback' => $fallback, 'skeleton' => $skeleton];

    $bindings = [
        '__NAME__' => $text('name', '12rem', '—'),
        '__STATUS__' => RecordParts::status(),
        '__WHEN__' => RecordParts::text('clock', ['sent_at'], '9rem'),
        '__ANSWERS__' => ['type' => 'list', 'paths' => ['answers_list'], 'fallback_template' => '',
            'template' => RecordParts::section('comment-dots', 'Answers', '__ITEMS__', ['tone' => 'primary', 'flush' => true]),
            'item' => ['html' => '<div class="px-3 py-2 border-top"><div class="text-muted text-break">__QUESTION__</div><div class="text-break" style="white-space: pre-line;">__ANSWER__</div></div>', 'bindings' => [
                '__QUESTION__' => $text('question', '11rem'),
                '__ANSWER__' => $text('answer', '8rem'),
            ]]],
        '__INFO__' => RecordParts::rows([
            ['envelope', 'Email', ['email']],
            ['phone', 'Mobile', ['phone']],
            ['user', 'Registered', ['who_label']],
            ['user-check', 'Verified', ['verified_label']],
            ['location-crosshairs', 'IP address', ['ip_address']],
            ['window-maximize', 'Browser', ['user_agent']],
        ]),
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__NAME__">
        <div>__WHEN__</div>
    </x-userinterface::record-header>

    __ANSWERS__

    <x-userinterface::record-section icon="circle-info" title="Details" flush>__INFO__</x-userinterface::record-section>
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
