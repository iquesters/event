@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make([$event->title]))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description(\Illuminate\Support\Str::limit((string) $event->description, 150) ?: $event->title))

@section('content')
@php
    $R = \Iquesters\Event\Models\EventRegistration::class;
    $money = fn ($v) => '₹'.rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $paidOpen = $event->is_paid && ! $registration && ! $closedReason && $mayRegister;
@endphp
<div class="d-grid gap-3">
    @if (session('success'))
        <div class="alert alert-success small mb-0">{{ session('success') }}</div>
    @endif

    <div class="row g-3">
        <div class="col-12 col-lg-8">
            {{-- With an agenda: it comes before the description. --}}
            @php($agendaFirst = $event->description && ! empty($schedule['days']))
            @include('event::partials.details', ['event' => $event, 'showOnlineLink' => $showOnlineLink ?? true, 'withDescription' => ! $agendaFirst])
            {{-- Agenda: the days and sessions; reserve a seat, change the days they come. --}}
            @include('event::partials.schedule', ['event' => $event, 'schedule' => $schedule ?? null, 'interactive' => true])
            @if ($agendaFirst)
                <div class="card border-0 shadow-sm mt-3"><div class="card-body small" style="white-space: pre-line;">{{ $event->description }}</div></div>
            @endif
        </div>

        {{-- Registration --}}
        <div class="col-12 col-lg-4">
            <div class="card border-0 shadow-sm" id="registration">
                <div class="card-body d-grid gap-2">
                    <h6 class="fs-6 mb-0">Registration</h6>
                    @if ($event->capacity !== null)
                        <div class="small text-muted">{{ $event->seatsLeft() }} of {{ $event->capacity }} places left</div>
                    @endif

                    @if ($event->is_paid)
                        {{-- What it costs --}}
                        <ul class="list-unstyled small mb-0">
                            {{-- The tickets people pick (made on the event, priced in commerce). --}}
                            @foreach ($prices as $ticket)
                                <li class="py-1">
                                    <div class="d-flex justify-content-between gap-2"><span>{{ $ticket['name'] }}</span><span class="fw-semibold text-nowrap">@if ($ticket['price'] < $ticket['regular_price'])<s class="fw-normal text-muted">{{ $money($ticket['regular_price']) }}</s> @endif{{ $ticket['price'] > 0 ? $money($ticket['price']) : 'Free' }}</span></div>
                                    @if ($ticket['price_note'])<div class="text-success-emphasis"><i class="fas fa-fw fa-tag"></i> {{ $ticket['price_note'] }}</div>@endif
                                    @if ($left = $passes['tickets'][$ticket['product_id']] ?? null)@if ($left['label'])<div class="fw-semibold {{ $left['availability'] === 'sold_out' ? 'text-danger' : 'text-warning-emphasis' }}">{{ $left['label'] }}</div>@endif @endif
                                    @if ($ticket['includes'])<div class="text-muted">Includes {{ $ticket['includes'] }}</div>@endif
                                    @include('event::partials.ticket-membership', ['ticket' => $ticket, 'event' => $event, 'money' => $money])
                                </li>
                            @endforeach
                            {{-- A meal people pay for: its own price under the tickets. --}}
                            @if ($meal && $meal['price'] > 0)
                                <li class="py-1">
                                    <div class="d-flex justify-content-between gap-2"><span>{{ $meal['label'] }}</span><span class="fw-semibold text-nowrap">{{ $money($meal['price']) }}</span></div>
                                    <div class="text-muted">{{ $meal['note'] }}</div>
                                </li>
                            @endif
                        </ul>
                    @endif
                    @if ($meal && $meal['price'] <= 0)
                        <div class="small"><i class="fas fa-fw fa-utensils text-muted"></i> {{ $meal['label'] }}</div>
                    @endif

                    @if ($registration)
                        @php($order = $registration->order)
                        <div class="alert {{ $registration->status === $R::STATUS_REGISTERED ? 'alert-success' : 'alert-warning' }} small py-2 mb-0">
                            @if ($registration->status === $R::STATUS_REGISTERED)
                                <i class="fas fa-fw fa-circle-check"></i> You're registered
                            @elseif ($registration->status === $R::STATUS_UNDER_REVIEW)
                                <i class="fas fa-fw fa-hourglass-half"></i> Payment sent: the organisers are checking it
                            @else
                                <i class="fas fa-fw fa-indian-rupee-sign"></i> Registered: waiting for your payment
                            @endif
                            @if ($registration->guests) · {{ 1 + $registration->guests }} people @endif
                            @if ($registration->attendLabel()) · {{ $registration->attendLabel() }} @endif
                            {{-- Venue and seating: their seats and entrance. --}}
                            @if (! empty($seats))<div class="mt-1"><i class="fas fa-fw fa-chair"></i> {{ count($seats) > 1 ? 'Your seats' : 'Your seat' }}: {{ implode(', ', $seats) }}</div>@endif
                            {{-- Joining online and confirmed: their link. --}}
                            @if ($registration->status === $R::STATUS_REGISTERED && $event->isHybrid() && $registration->anyOnline() && $event->online_url)
                                <div class="mt-1"><i class="fas fa-fw fa-video"></i> <a href="{{ $event->online_url }}" target="_blank" rel="noopener nofollow">Join online</a></div>
                            @endif
                            @if ($order)<div class="mt-1">Order <span class="font-monospace">{{ $order->reference }}</span> · {{ $money($order->total) }}</div>@endif
                        </div>
                        @if ($payBy ?? null)
                            {{-- The time to book: payment details not sent by then, the booking is cancelled. --}}
                            <div class="small text-danger mb-2" data-pay-by="{{ $payBy->copy()->utc()->format('Y-m-d\TH:i:s\Z') }}">
                                <i class="fas fa-fw fa-clock"></i> <strong>Your seats are on hold: pay within <span class="js-pay-left">{{ max(0, (int) ceil(now()->diffInSeconds($payBy, false) / 60)) }} min</span>.</strong> After that they go back to everyone else.
                            </div>
                            <script>
                                (function () {
                                    var box = document.currentScript.previousElementSibling, end = Date.parse(box.dataset.payBy), out = box.querySelector('.js-pay-left');
                                    (function tick() {
                                        var s = Math.max(0, Math.round((end - Date.now()) / 1000));
                                        out.textContent = s > 0 ? Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') : '0:00';
                                        if (s > 0) { setTimeout(tick, 1000); } else { setTimeout(function () { location.reload(); }, 3000); }
                                    })();
                                })();
                            </script>
                        @endif
                        @if ($payUrl)
                            <a href="{{ $payUrl }}" class="btn btn-sm btn-primary">{{ $registration->status === $R::STATUS_UNDER_REVIEW ? 'See payment' : 'Pay now' }}</a>
                        @endif
                        {{-- The second actions side by side (Pay now stays alone above: the main one). --}}
                        @if (($changeFormId ?? null) || $editFormId)
                        <div class="d-flex flex-wrap gap-2 event-second-actions">
                        @endif
                        @if ($changeFormId ?? null)
                            {{-- Before going on to pay: change who comes (form schema event-paid-change-{uid}). --}}
                            <a href="#change-registration" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="change-registration"><i class="fas fa-fw fa-user-plus"></i> Change registration</a>
                        @endif
                        @if ($editFormId)
                            {{-- Correct names, mobiles, meals, a member's details: until registration closes. --}}
                            <a href="#edit-registration" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="edit-registration"><i class="fas fa-fw fa-pen"></i> Edit details</a>
                        @endif
                        @if (($changeFormId ?? null) || $editFormId)
                        </div>
                        <style>.event-second-actions > .btn { flex: 1 1 10rem; white-space: nowrap; }</style>
                        @endif
                        @if (($mayCancel ?? true) && ! $event->isPast() && $event->status !== \Iquesters\Event\Models\Event::STATUS_CANCELLED && ! ($order && $order->isPaid() && (float) $order->total > 0))
                            {{-- Form schema event-registration-cancel (a paid registration only before it's paid). --}}
                            <div class="event-cancel-action">
                                @include('userinterface::components.form', ['id' => \Iquesters\Event\Support\EventForms::CANCEL_REGISTRATION, 'entity_uid' => $event->uid, 'formData' => ''])
                            </div>
                            <style>
                                /* A button-only form: sized like the buttons above it (full width, small), red outline as it cancels. */
                                .event-cancel-action .lab-form-actions { margin-top: 0; padding: 0; border-top: 0; position: static; background: transparent; display: block; }
                                .event-cancel-action .ui-form-schema-label { display: none; }
                                .event-cancel-action .lab-form-actions .btn[type="submit"] {
                                    width: 100%; min-height: 0; padding: 0.25rem 0.5rem; font-size: 0.875rem; font-weight: 400; border-radius: var(--bs-border-radius-sm);
                                    background: transparent; border-color: var(--bs-danger); color: var(--bs-danger);
                                }
                                .event-cancel-action .lab-form-actions .btn[type="submit"]:hover,
                                .event-cancel-action .lab-form-actions .btn[type="submit"]:focus-visible,
                                .event-cancel-action .lab-form-actions .btn[type="submit"]:active {
                                    background: var(--bs-danger); border-color: var(--bs-danger); color: #fff;
                                }
                            </style>
                        @endif
                    @elseif ($event->isBookedElsewhere())
                        @include('event::partials.booking-link', ['event' => $event, 'button' => 'btn btn-sm btn-primary'])
                    @elseif ($closedReason)
                        <div class="text-muted small">{{ $closedReason }}</div>
                        @if ($event->is_paid && $membershipUrl)
                            <div class="small">Not a member yet? <a href="{{ $membershipUrl }}">Become a member of {{ $event->organisation?->name }}</a>.</div>
                        @endif
                    @elseif (! $mayRegister)
                        <div class="text-muted small">Only members of {{ $event->organisation?->name }} can register.</div>
                    @elseif ($event->is_paid)
                        <div class="small text-muted">Register with the form below.</div>
                    @else
                        {{-- Form schema event-registration (guests, note), or the event's own with "Which days will you come?". --}}
                        @include('userinterface::components.form', ['id' => $registrationFormId ?? \Iquesters\Event\Support\EventForms::REGISTRATION, 'entity_uid' => $event->uid, 'formData' => json_encode(['guests' => 0])])
                    @endif

                    {{-- Feedback: attendees once it has started; the rating once it is over. --}}
                    @if ($rating)
                        <div class="small"><i class="fas fa-star text-warning"></i> <span class="fw-semibold">{{ $rating['average'] }}</span> / 5
                            <span class="text-muted">from {{ $rating['responses'] }} {{ \Illuminate\Support\Str::plural('response', $rating['responses']) }}</span></div>
                    @endif
                    @if (! $feedbackClosed)
                        <a href="{{ route('events.feedback.show', $event->uid) }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-fw fa-star"></i> Give feedback</a>
                    @endif

                    @if ($canManage)
                        <hr class="my-2">
                        <div class="d-flex gap-2">
                            <a href="{{ route('events.manage.edit', $event->uid) }}" class="btn btn-sm btn-outline-secondary flex-fill">Edit</a>
                            <a href="{{ route('events.manage.attendees', $event->uid) }}" class="btn btn-sm btn-outline-secondary flex-fill">Attendees</a>
                            @if ($event->feedback_enabled)
                                <a href="{{ route('events.manage.feedback.results', $event->uid) }}" class="btn btn-sm btn-outline-secondary flex-fill">Feedback</a>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if ($changeFormId ?? null)
        {{-- Form schema event-paid-change-{uid}: who comes, changed before going on to pay (the same order, at today's prices). --}}
        <div class="collapse {{ request()->boolean('change') ? 'show' : '' }}" id="change-registration">
            <div class="card border-0 shadow-sm" id="register">
                <div class="card-body">
                    <h5 class="fs-6 mb-1">Change your registration</h5>
                    <p class="small text-muted mb-3">Add or remove guests, or change anyone's details. The total is worked out again at today's prices; your order number stays the same. You can do this until you continue to payment.</p>
                    @include('userinterface::components.form', ['id' => $changeFormId, 'entity_uid' => $event->uid, 'formData' => json_encode($changeFormData, JSON_UNESCAPED_UNICODE)])
                </div>
            </div>
        </div>
    @endif

    @if ($editFormId)
        {{-- Form schema event-registration-edit-{uid}: the same people, their details corrected. --}}
        <div class="collapse {{ request()->boolean('edit') ? 'show' : '' }}" id="edit-registration">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="fs-6 mb-1">Edit your details</h5>
                    <p class="small text-muted mb-3">You can correct these until registration closes. Your {{ \Iquesters\Event\Support\EventWords::t('ticket') }}, who is an adult or a child, membership and the number of guests stay as they are.</p>
                    @include('userinterface::components.form', ['id' => $editFormId, 'entity_uid' => $event->uid, 'formData' => json_encode($editFormData, JSON_UNESCAPED_UNICODE)])
                </div>
            </div>
        </div>
    @endif

    @if ($paidOpen)
        {{-- The paid registration form (form schema event-paid-registration-{uid}): you, your guests, donation, terms → the pay page. --}}
        <div class="card border-0 shadow-sm" id="register">
            <div class="card-body">
                <h5 class="fs-6 mb-1">Register</h5>
                <p class="small text-muted mb-3">Add everyone coming with you. You pay for everyone at once on the next page (UPI); your registration is confirmed when the organisers verify the payment.</p>
                @include('userinterface::components.form', ['id' => $paidFormId, 'entity_uid' => $event->uid, 'formData' => json_encode($paidFormData, JSON_UNESCAPED_UNICODE)])
            </div>
        </div>
    @endif
</div>
@if ($paidOpen || ($changeFormId ?? null))
    {{-- The total, above the terms: worked out by the server (the same ticket rules as the order) as the form is filled in. --}}
    <script>
        // The form draws itself after the page loads: start once its Total section is there.
        window.addEventListener('load', () => {
            const card = document.getElementById('register');
            if (!card) return;
            const ready = () => card.querySelector('[data-section-id="summary"] .lab-form-section-body');
            if (ready()) return startTotal(card);
            const watch = new MutationObserver(() => { if (ready()) { watch.disconnect(); startTotal(card); } });
            watch.observe(card, { childList: true, subtree: true });
        });
        function startTotal(card) {
            const form = card.querySelector('form');
            const section = card.querySelector('[data-section-id="summary"] .lab-form-section-body');
            if (!form || !section || section.querySelector('.lab-order-summary')) return;
            const money = (v) => '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 });
            const box = document.createElement('div');
            box.className = 'col-12';
            box.innerHTML = '<div class="lab-order-summary p-3"><div class="d-grid gap-1 small" data-lines></div>'
                + '<div class="d-flex justify-content-between align-items-baseline border-top mt-2 pt-2"><span class="fw-semibold">Total</span><span class="lab-order-total" data-total>…</span></div></div>';
            section.appendChild(box);
            const linesEl = box.querySelector('[data-lines]');
            const totalEl = box.querySelector('[data-total]');
            const row = (left, right, muted) => {
                const div = document.createElement('div');
                div.className = 'd-flex justify-content-between gap-2' + (muted ? ' text-muted' : '');
                const a = document.createElement('span'); a.textContent = left;
                const b = document.createElement('span'); b.className = 'text-nowrap'; b.textContent = right;
                div.append(a, b);
                return div;
            };
            let timer = null, seq = 0;
            const refresh = async () => {
                const mine = ++seq;
                const payload = typeof serializeDynamicFormPayload === 'function' && form.__formMeta
                    ? serializeDynamicFormPayload(form, form.__formMeta)
                    : Object.fromEntries(new FormData(form));
                try {
                    const res = await fetch(@json(route('events.pay-quote', $event->uid)), {
                        method: 'POST', credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                        body: JSON.stringify(payload instanceof FormData ? Object.fromEntries(payload) : payload),
                    });
                    const json = await res.json();
                    if (mine !== seq || !json?.data) return;
                    const q = json.data;
                    linesEl.replaceChildren(...q.lines.map(l => row(l.who + (l.ticket ? ' · ' + l.ticket : ''), l.price === null ? '–' : (l.price > 0 ? money(l.price) : 'Free'), l.price === null)));
                    if (q.code) {
                        // A free pass or discount code: what it takes off, or why it can't be used.
                        if (q.discount > 0) linesEl.append(row('Code ' + q.code.code, '−' + money(q.discount)));
                        const said = document.createElement('div');
                        said.className = q.code.ok ? 'text-success' : 'text-danger';
                        said.textContent = q.code.message;
                        linesEl.append(said);
                    }
                    if (q.donation > 0) {
                        // Their gift, thanked right away.
                        const gift = row('Your donation', money(q.donation));
                        const thanks = document.createElement('div');
                        thanks.className = 'text-success';
                        thanks.innerHTML = '<i class="fas fa-heart me-1"></i>Thank you for your support!';
                        linesEl.append(gift, thanks);
                    }
                    totalEl.textContent = money(q.total);
                } catch (e) { /* the total stays as it was */ }
            };
            const later = () => { clearTimeout(timer); timer = setTimeout(refresh, 350); };
            form.addEventListener('input', later);
            form.addEventListener('change', later);
            // Any tap on a button or a choice (an amount drawn as a button is a label over a radio):
            // phones don't always send "change" for a tap on a label, or for one already shown picked.
            form.addEventListener('click', (e) => { if (e.target.closest('button, label, input[type="radio"], input[type="checkbox"]')) later(); });
            // Back on the page (a phone's back button keeps the page and its picks): work it out again.
            window.addEventListener('pageshow', (e) => { if (e.persisted) later(); });
            setTimeout(refresh, 300);
        }
    </script>
@endif
{{-- Arrived from the public page's "Get tickets" (?register=1), after signing in or up: straight to the form. --}}
@if (request()->boolean('register'))
    <script>
        window.addEventListener('load', () => {
            const target = document.getElementById('register') || document.getElementById('registration');
            if (target) {
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                setTimeout(() => target.querySelector('input:not([type=hidden]), select, textarea')?.focus({ preventScroll: true }), 600);
            }
        });
    </script>
@endif
@endsection
