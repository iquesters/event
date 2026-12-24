{{-- A registration: who, the order, each person with their ticket and meal, the pay link. The registration page and the Attendees side panel. --}}
@php
    $order = $registration->order;
    $money = fn ($v) => '₹'.number_format((float) $v, 2);
@endphp
    <div class="card border-0 shadow-sm">
        <div class="card-body small">
            <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                <div>
                    <h5 class="fs-6 mb-1">{{ $registration->displayName() }}</h5>
                    <div class="text-muted">{{ $registration->email ?: $registration->user?->email }}@if ($registration->phone) · {{ $registration->phone }}@endif</div>
                    <div class="text-muted">Registered {{ \Iquesters\Foundation\Support\LocalTime::show($registration->created_at, 'datetime') }}@if ($registration->source === 'admin') by an admin @endif</div>
                </div>
                <div class="text-end">
                    <div class="fw-semibold">{{ $registration->statusLabel() }}</div>
                    @if ($registration->attendLabel())<div><span class="badge text-bg-light border">{{ $registration->attendLabel() }}</span></div>@endif
                    @if ($order)
                        <div class="font-monospace">{{ $order->reference }}</div>
                        <div>{{ $money($order->total) }} · {{ $order->statusLabel() }}</div>
                        @if ($order->discount_code)
                            <div class="text-muted">{{ $order->isComplimentary() ? 'Free pass' : 'Code' }} <span class="font-monospace">{{ $order->discount_code }}</span></div>
                        @endif
                    @endif
                </div>
            </div>

            @php($people = $registration->peopleList())
            @if ($people)
                <div class="table-responsive">
                    <table class="table table-sm mb-2">
                        <thead><tr class="text-muted"><th>Person</th><th>{{ \Iquesters\Event\Support\EventWords::t('Ticket') }}</th><th>Gender</th><th>Age</th><th>Meal</th><th class="d-none d-md-table-cell">Contact</th></tr></thead>
                        <tbody>
                            @foreach ($people as $person)
                                <tr>
                                    <td>{{ $person['name'] ?? '' }} @if (($person['role'] ?? '') === 'registrant')<span class="badge text-bg-light">registrant</span>@elseif (! empty($person['relation']))<span class="text-muted small">({{ \Iquesters\Event\Models\EventRegistration::relationLabel($person['relation']) }})</span>@endif @if ($event->isHybrid()) <span class="badge text-bg-light border">{{ \Iquesters\Event\Models\EventRegistration::ATTEND_MODES[$registration->attendModeOf((array) $person)] }}</span>@endif
                                        {{-- Joining as a member: what they gave (e.g. their batch, "ISC 2005"). --}}
                                        @if (! empty($person['member_details']['summary']))<div class="text-muted">{{ $person['member_details']['summary'] }}</div>@endif</td>
                                    <td>{{ $person['ticket'] ?? '' }}</td>
                                    <td>{{ \Iquesters\Event\Models\EventRegistration::genderLabel($person['gender'] ?? null) }}</td>
                                    <td>{{ ($person['age_group'] ?? 'adult') === 'child' ? 'Child' : 'Adult' }}</td>
                                    <td>{{ \Iquesters\Event\Models\EventRegistration::mealLabel($person['meal'] ?? null) }}</td>
                                    <td class="d-none d-md-table-cell">{{ $person['email'] ?? '' }}@if (! empty($person['phone'])) · {{ $person['phone'] }}@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="mb-2">{{ 1 + $registration->guests }} {{ \Illuminate\Support\Str::plural('person', 1 + $registration->guests) }}</p>
            @endif
            @if ((float) $registration->donation > 0)<p class="mb-2">Donation: {{ $money($registration->donation) }}</p>@endif
            {{-- Corrections: who changed what, when. --}}
            @php($edits = $registration->edits)
            @if ($edits->isNotEmpty())
                <div class="mb-2">
                    <div class="text-muted mb-1">Changes</div>
                    <ul class="list-unstyled mb-0">
                        @foreach ($edits->reverse() as $edit)
                            <li class="mb-1">
                                <span class="text-muted">{{ \Iquesters\Foundation\Support\LocalTime::show($edit->created_at, 'shorttime') }} · {{ $edit->by_name ?? 'Someone' }}{{ $edit->admin ? ' (admin)' : '' }}:</span>
                                {{ implode('; ', $edit->lines()) }}
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if (\Iquesters\Event\Support\EventRegistrationEditor::mayEdit(auth()->user(), $registration, true) && ! request()->routeIs('events.manage.registrations.show'))
                <a href="{{ route('events.manage.registrations.show', $registration->uid) }}#edit" class="btn btn-sm btn-outline-secondary mb-2"><i class="fas fa-fw fa-pen"></i> Correct the details</a>
            @endif
            @if ($registration->note)<p class="mb-2 text-muted">Note: {{ $registration->note }}</p>@endif

            <div class="d-flex flex-wrap gap-2 align-items-center">
                @if ($recordPaymentUrl ?? null)
                    <a href="{{ $recordPaymentUrl }}" class="btn btn-sm btn-primary">Record a payment</a>
                @endif
                @if ($payUrl)
                    <span class="text-muted">Pay link to send: <span class="font-monospace text-break">{{ $payUrl }}</span></span>
                @endif
            </div>
        </div>
    </div>

