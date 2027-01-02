{{--
    Record component "feedback_form.details": a feedback form opened from an event's Feedback forms
    (the view mode of the form event-feedback-form-edit). Its numbers, and the links to its questions,
    responses, results, CSV and poster. Filled in the browser from
    /events/manage/feedback/forms/data/{uid} (Support\FeedbackCard; see user-interface
    docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $link = fn (string $path, string $icon, string $label) => [
        'type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'fallback_template' => '',
        'template' => '<a class="btn btn-sm btn-outline-secondary" href="__VALUE__" target="_blank" rel="noopener"><i class="fas fa-fw fa-'.$icon.' text-primary" aria-hidden="true"></i> '.$label.'</a>',
    ];

    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['title'], 'fallback' => '—', 'skeleton' => '12rem'],
        '__STATUS__' => RecordParts::status(),
        '__FINISHED__' => RecordParts::stat('circle-check', 'Finished', ['finished_label']),
        '__UNFINISHED__' => RecordParts::stat('circle-half-stroke', 'Not finished', ['unfinished_label'], 'secondary'),
        '__QUESTIONS__' => $link('questions_url', 'list-check', 'Questions'),
        '__RESPONSES__' => $link('responses_url', 'users', 'Responses'),
        '__RESULTS__' => $link('results_url', 'star', 'Results'),
        '__CSV__' => $link('csv_url', 'download', 'CSV'),
        '__POSTER__' => $link('poster_url', 'qrcode', 'QR poster'),
        '__COPY__' => [
            'type' => 'template', 'fields' => ['value' => ['paths' => ['link']]], 'condition' => 'value', 'fallback_template' => '',
            'template' => '<button type="button" class="btn btn-sm btn-outline-secondary" data-url="__VALUE__" onclick="navigator.clipboard.writeText(this.dataset.url).then(() => window.showSnackbar?.(\'Link copied\', \'success\'))"><i class="fas fa-fw fa-copy text-primary" aria-hidden="true"></i> Copy link</button>',
        ],
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__NAME__" />

    <div class="d-flex flex-wrap gap-2">__FINISHED__ __UNFINISHED__</div>

    <div class="d-flex flex-wrap gap-2">__QUESTIONS__ __RESPONSES__ __RESULTS__ __CSV__ __POSTER__ __COPY__</div>
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
