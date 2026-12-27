{{-- The event form's Review step: the booking link (BookingLink::previewField). --}}
@if ($url)
    <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="small text-break">{{ $url }}</span>
        <a href="{{ $url }}" target="_blank" rel="noopener nofollow" class="btn btn-sm btn-outline-primary"><i class="fas fa-fw fa-arrow-up-right-from-square"></i> Test link</a>
    </div>
@else
    <p class="small text-body-secondary mb-0">Enter the booking link on the Registration step.</p>
@endif
