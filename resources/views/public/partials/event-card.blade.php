{{--
    One event as a card on /explore/events (the rows and the grid): the picture on top, the
    details below, the price at the foot, all in one card. $card: an array from
    Support\PublicEvents::card(), or null for the page's <template>: the same markup, empty,
    which the page's script copies and fills from the API (data-f marks each part it fills),
    so the card is written only here.
--}}
@php($c = $card ?? null)
@php($online = ($c['location_type'] ?? null) === 'online')
<a href="{{ $c['url'] ?? '#' }}" class="pc {{ ($c['past'] ?? false) ? 'is-past' : '' }}" data-f="link"
   style="--from: {{ $c['colors']['from'] ?? '#4f46e5' }}; --to: {{ $c['colors']['to'] ?? '#7c3aed' }};">
    <div class="pc-poster">
        <img src="{{ $c['cover_url'] ?? '' }}" alt="" loading="lazy" data-f="cover" @unless ($c['cover_url'] ?? null) hidden @endunless>
        {{-- No cover: the event's colours, a large faded icon and the organiser (the title is just below). --}}
        <div class="pc-art" data-f="art" @if ($c['cover_url'] ?? null) hidden @endif>
            <i class="fas {{ $online ? 'fa-video' : 'fa-calendar-day' }} pc-art-icon" data-f="art-icon" aria-hidden="true"></i>
            <span class="pc-art-org" data-f="art-org">{{ $c['organisation']['name'] ?? '' }}</span>
        </div>
        <span class="pc-date" aria-hidden="true">
            <span class="pc-date-day" data-f="day">{{ $c['day_label'] ?? '' }}</span>
            <span class="pc-date-month" data-f="month">{{ $c['month_label'] ?? '' }}</span>
        </span>
        <span class="pc-tags">
            <span class="pc-tag pc-tag-dark" data-f="cancelled" @unless ($c['cancelled'] ?? false) hidden @endunless>Cancelled</span>
            <span class="pc-tag pc-tag-ok" data-f="registered" @unless (($c['registered'] ?? false) && ! ($c['to_pay'] ?? false)) hidden @endunless><i class="fas fa-check"></i> Going</span>
            <span class="pc-tag" data-f="to-pay" @unless ($c['to_pay'] ?? false) hidden @endunless><i class="fas fa-indian-rupee-sign"></i> Pay now</span>
            <span class="pc-tag" data-f="members" @unless (($c['visibility'] ?? null) === 'members') hidden @endunless><i class="fas fa-lock"></i> Members</span>
        </span>
    </div>
    <div class="pc-body">
        {{-- Shown in the viewer's zone and format; on a visitor's first page (the server doesn't know them yet) local-time.js rewrites it. --}}
        <time class="pc-when" datetime="{{ $c['starts_at'] ?? '' }}" @unless (\Iquesters\Foundation\Support\LocalTime::knowsViewer()) data-local="daytime" @endunless data-f="when">{{ $c['when_label'] ?? '' }}</time>
        <h3 class="pc-title" data-f="title">{{ $c['title'] ?? '' }}</h3>
        <div class="pc-where"><i class="fas {{ $online ? 'fa-video' : 'fa-location-dot' }}" data-f="where-icon"></i> <span data-f="where">{{ $c['where_label'] ?? '' }}</span></div>
        <div class="pc-foot">
            <span class="pc-price" data-f="price">{{ $c['price_label'] ?? '' }}</span>
            <span class="pc-go" aria-hidden="true"><i class="fas fa-arrow-right"></i></span>
        </div>
    </div>
</a>
