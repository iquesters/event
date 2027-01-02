@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Attendees', $event->title]))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('Who registered'))

@php
    $R = \Iquesters\Event\Models\EventRegistration::class;
    $money = fn ($v) => '₹'.number_format((float) $v, 2);
@endphp

@section('content')
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    @if (session('success'))<div class="alert alert-success small mb-0">{{ session('success') }}</div>@endif

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('events.manage.edit', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> {{ $event->title }}</a>
        <div class="d-flex flex-wrap gap-2">
            @if ($addFormId)
                <a href="#add-attendee" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="add-attendee"><i class="fas fa-fw fa-user-plus"></i> Add attendee</a>
            @endif
            @if ($event->is_paid)
                <a href="{{ route('events.manage.codes', $event->uid) }}" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-ticket"></i> Free passes and codes</a>
            @endif
            @if ($reminder)
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#send-reminder"><i class="fas fa-fw fa-bell"></i> Send reminder</button>
            @endif
            @if ($message)
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#send-message"><i class="fas fa-fw fa-envelope"></i> Send message</button>
            @endif
            <a href="{{ route('events.manage.check-in', $event->uid) }}" class="btn btn-sm btn-primary"><i class="fas fa-fw fa-qrcode"></i> Check-in</a>
            <a href="{{ route('events.manage.export', $event->uid) }}" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-download"></i> Download CSV</a>
        </div>
    </div>

    @if ($reminder)
        {{-- Asks first: how many get it, how, and when the last one went. --}}
        <div class="modal fade" id="send-reminder" tabindex="-1" aria-labelledby="send-reminder-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6" id="send-reminder-title">Send reminder</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body small">
                        @if ($reminder['last'])
                            <p class="text-muted mb-2">Last sent: {{ \Iquesters\Foundation\Support\LocalTime::at($reminder['last'])->format(\Iquesters\Foundation\Support\LocalTime::style('datetime')) }}</p>
                        @endif
                        @if ($reminder['channels'])
                            <p class="mb-3">{{ $reminder['count'] }} {{ \Illuminate\Support\Str::plural('registration', $reminder['count']) }} will get the reminder by {{ implode(' and ', $reminder['channels']) }}.</p>
                            {{-- Form schema event-send-reminder; {uid} = the event. --}}
                            @include('userinterface::components.form', ['id' => \Iquesters\Event\Support\EventForms::SEND_REMINDER, 'entity_uid' => $event->uid, 'formData' => json_encode(['last' => $reminder['last']])])
                        @elseif ($reminder['waits_for_queue'])
                            <p class="mb-0">Messages to everyone can't be sent yet: the platform's message queue is off. Only its administrator can switch it on.</p>
                        @else
                            <p class="mb-0">The message "Reminder before the event" is switched off. Switch it on in the organisation's notification settings first.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($message)
        {{-- The organiser's own words, to everyone or to some, with a preview. --}}
        <div class="modal fade" id="send-message" tabindex="-1" aria-labelledby="send-message-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6" id="send-message-title">Send message</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    {{-- No padding below the form: its Send bar stays at the bottom while scrolling. --}}
                    <div class="modal-body small{{ $message['open'] ? ' pb-0' : '' }}">
                        @if ($message['last'])
                            <p class="text-muted mb-2">Last sent: {{ \Iquesters\Foundation\Support\LocalTime::at($message['last'])->format(\Iquesters\Foundation\Support\LocalTime::style('datetime')) }}</p>
                        @endif
                        @if ($message['open'])
                            {{-- Form schema event-message; {uid} = the event. A template: the list of people loads when the window first opens, not with the page. --}}
                            <template>
                            @include('userinterface::components.form', ['id' => \Iquesters\Event\Support\EventForms::MESSAGE, 'entity_uid' => $event->uid, 'formData' => json_encode(['last' => $message['last'], 'by' => array_slice($message['open'], 0, 1)])])
                            </template>
                        @elseif ($message['waits_for_queue'])
                            <p class="mb-0">Messages to everyone can't be sent yet: the platform's message queue is off. Only its administrator can switch it on.</p>
                        @else
                            <p class="mb-0">Messages are switched off. Switch Email or WhatsApp on in the organisation's notification settings first.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Head counts (paid: confirmed only, for the caterer). --}}
    @php($mealTotals = collect($totals['meals'] ?? [])->map(fn ($n, $kind) => $n.' '.\Iquesters\Event\Models\EventRegistration::mealLabel((string) $kind))->implode(' · '))
    <div class="row g-2 small">
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted">Registrations</div><div class="fs-5 fw-semibold">{{ $totals['registrations'] }}</div></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted">People @if ($event->is_paid)(confirmed)@endif</div><div class="fs-5 fw-semibold">{{ $event->is_paid ? $totals['confirmed_people'].' / '.$totals['people'] : $totals['people'] }}</div>@if ($event->capacity)<div class="text-muted">{{ $event->capacity }} places</div>@endif</div></div></div>
        @if ($event->is_paid)
            <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2">@if ($totals['meals'] !== null)<div class="text-muted">Meals (confirmed)</div><div class="fw-semibold">{{ $mealTotals }}</div>@else<div class="text-muted">Who comes (confirmed)</div>@endif<div class="text-muted">{{ $totals['adults'] }} adults · {{ $totals['children'] }} children</div>@if (isset($totals['in_person_people']))<div class="text-muted">{{ $totals['in_person_people'] }} in person · {{ $totals['online_people'] }} online</div>@endif</div></div></div>
            <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted">Paid</div><div class="fs-5 fw-semibold">{{ $money($totals['paid']) }}</div></div></div></div>
        @elseif ($totals['meals'] !== null)
            <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted">Meals</div><div class="fw-semibold">{{ $mealTotals }}</div></div></div></div>
        @endif
    </div>

    @if ($addFormId)
        {{-- Form schema event-add-attendee-{uid}: crew and invited guests (free), or people paying at the desk. --}}
        <div class="collapse" id="add-attendee">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fs-6 mb-1">Add attendee</h6>
                    <p class="small text-muted mb-3">For crew and invited guests pick their admin-only {{ \Iquesters\Event\Support\EventWords::t('ticket') }} (e.g. Crew ₹0). Otherwise an order is made: record the cash in Payments → Record a payment (its reference is shown after adding), or send them the pay link from their registration.</p>
                    @include('userinterface::components.form', ['id' => $addFormId, 'entity_uid' => $event->uid, 'formData' => json_encode(['guests' => []])])
                </div>
            </div>
        </div>
    @endif

    {{-- The list: the generic table "event-attendees" with this event's rows. Each row is a card
         (record component event.attendee) with a coloured status badge; the side panel shows the
         registration and, while it can be, the Cancel form (form schema event-registration-admin-cancel). --}}
    @if ($table)
        <div class="d-flex flex-column" style="height: 70vh; min-height: 420px;">
            @include('userinterface::components.table', ['table_schema' => $table, 'dataUrl' => $dataUrl, 'create' => null])
        </div>
    @else
        <div class="alert alert-warning small mb-0">The list needs the user-interface module.</div>
    @endif
</div>
@if ($message && $message['open'])
<script>
    document.getElementById('send-message').addEventListener('show.bs.modal', (e) => {
        const template = e.target.querySelector('template');
        if (! template) return;
        template.replaceWith(template.content);
        setupForm(e.target.querySelector('form'));
    });
</script>
@endif
@endsection
