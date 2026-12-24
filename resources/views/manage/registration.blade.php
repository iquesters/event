@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Registration', $registration->displayName() ?? '', $event->title]))

@php
    $order = $registration->order;
    $money = fn ($v) => '₹'.number_format((float) $v, 2);
@endphp

@section('content')
<div class="d-grid gap-3">
    <a href="{{ route('events.manage.attendees', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Attendees of {{ $event->title }}</a>

    @include('event::manage.partials.registration-card', ['event' => $event, 'registration' => $registration, 'payUrl' => $payUrl, 'recordPaymentUrl' => $recordPaymentUrl])

    @if ($editFormId)
        {{-- Form schema event-registration-admin-edit-{event uid}; {uid} = the registration. Any time. --}}
        <div class="card border-0 shadow-sm" id="edit">
            <div class="card-body">
                <h6 class="fs-6 mb-1">Correct the details</h6>
                <p class="small text-muted mb-3">Names, mobiles, gender, meals and members' details. Each change is kept below. {{ \Iquesters\Event\Support\EventWords::t('Tickets') }}, adult or child, membership and the number of guests stay as they are.</p>
                @include('userinterface::components.form', ['id' => $editFormId, 'entity_uid' => $registration->uid, 'formData' => json_encode($editFormData, JSON_UNESCAPED_UNICODE)])
            </div>
        </div>
    @endif

    @if ($unlockFormId ?? null)
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <h6 class="fs-6 mb-1">Let them change it again</h6>
                <p class="text-muted mb-2">{{ $registration->displayName() }} went on to pay but hasn't sent payment details, so the people and {{ \Iquesters\Event\Support\EventWords::t('tickets') }} are fixed. Unlocking lets them add or remove guests again before paying. Do this only if they confirm they haven't paid yet.</p>
                {{-- Form schema event-registration-admin-unlock; {uid} = the registration. --}}
                @include('userinterface::components.form', ['id' => $unlockFormId, 'entity_uid' => $registration->uid, 'formData' => ''])
            </div>
        </div>
    @endif

    @if ($canCancel)
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <h6 class="fs-6 mb-1">Cancel this registration</h6>
                <p class="text-muted mb-2">Frees its places{{ $order ? ' and cancels order '.$order->reference : '' }}. Paid registrations can't be cancelled here.</p>
                {{-- Form schema event-registration-admin-cancel; {uid} = the registration. --}}
                @include('userinterface::components.form', ['id' => \Iquesters\Event\Support\EventForms::ADMIN_CANCEL_REGISTRATION, 'entity_uid' => $registration->uid, 'formData' => ''])
            </div>
        </div>
    @endif
</div>
@endsection
