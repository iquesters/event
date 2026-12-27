{{-- An event booked on another website: the price as typed and the button that opens its link. $event, $button: its classes. --}}
@php($booking = \Iquesters\Event\Support\BookingLink::payload($event))
@if ($booking['open'])
    <div class="fw-semibold mb-2">{{ $booking['price_text'] ?: 'See booking site' }}</div>
    <a href="{{ \Iquesters\Event\Support\BookingLink::openUrl($event, auth()->user()) }}" target="_blank" rel="noopener nofollow" class="{{ $button }}">{{ $booking['label'] }}</a>
    <div class="small text-muted mt-2">You'll book on {{ $booking['host'] }}. {{ \Iquesters\Event\Support\EventWords::t('Payment, tickets and refunds are handled by') }} {{ $event->organisation?->name ?? 'the organiser' }}, not {{ config('app.name') }}.</div>
@else
    <div class="d-flex align-items-center gap-2 text-muted"><i class="fas fa-circle-info"></i><span>{{ $booking['closed_reason'] }}</span></div>
@endif
