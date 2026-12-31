{{--
    /explore/events (ExploreEventController): the events home page. For a site with not many
    events, so no categories: a featured banner (the next few events), rows of poster cards
    (This week, From your communities, Communities to join, Past events), each only when it
    has something, then All events: the grid with the search and filters.
    Everything is in the HTML first (search engines, shared links); the grid's search, filters
    and "Load more" call the same API as the apps ($apiUrl) and fill copies of the card <template>.
    $featured, $week, $mine, $past, $communities, $cards, $total, $hasMore, $filters, $apiUrl.
--}}
@php
    $appName = \Iquesters\UserInterface\Support\Assets::appName();
    $signedIn = auth()->check();
    $signInUrl = \Illuminate\Support\Facades\Route::has('login') ? route('login', ['redirect_url' => request()->fullUrl()]) : null;
    $communitiesUrl = \Illuminate\Support\Facades\Route::has('organisations.explore') ? route('organisations.explore') : null;
    $when = $filters['when'] ?? 'upcoming';
    $chips = [
        'when' => ['upcoming' => 'Upcoming', 'week' => 'This week', 'past' => 'Past'],
        'mode' => ['' => 'Anywhere', 'in_person' => 'In person', 'online' => 'Online'],
        'price' => ['' => 'Any price', 'free' => 'Free', 'paid' => 'Paid'],
    ];
    $countText = fn (int $n) => $n === 1 ? '1 event' : $n.' events';
    $home = $filters === [];
    $knowsViewer = \Iquesters\Foundation\Support\LocalTime::knowsViewer();
    // The words on a banner's button.
    $cta = fn (array $c) => match (true) {
        $c['to_pay'] ?? false => 'Pay now',
        ($c['registration_status'] ?? null) === 'payment_under_review' => 'Payment being checked',
        $c['registered'] => "You're going",
        $c['cancelled'] => 'Cancelled',
        ! $c['registration_open'] => 'See details',
        $c['is_paid'] => 'Book tickets',
        default => 'Register',
    };
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Events · {{ $appName }}</title>
    <link rel="icon" href="{{ \Iquesters\UserInterface\Support\Assets::faviconUrl() }}">
    <meta name="description" content="Events you can go to on {{ $appName }}: find one, see the details and register.">
    <link rel="canonical" href="{{ route('events.explore') }}">
    <meta property="og:title" content="Events · {{ $appName }}">
    <meta property="og:description" content="{{ $total ? $countText($total).' coming up' : 'Events' }} on {{ $appName }}.">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ route('events.explore') }}">
    @php($ogImage = collect($featured)->merge($cards)->pluck('cover_url')->filter()->first())
    @if ($ogImage)<meta property="og:image" content="{{ $ogImage }}">@endif
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/5.3.0/css/bootstrap.min.css" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css" integrity="sha512-Evv84Mr4kqVGRNSgIGL/F/aIDqQb7xQ2vcrdIwxfjThSH8CSR7PBEakCr51Ck+w+/U6swU2Im1vVX0SVk9ABhg==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <style>
        :root {
            --ink: #14161f; --ink-soft: #5d6275; --line: rgba(20, 22, 35, .09);
            --accent: {{ \Iquesters\Event\Models\Event::DEFAULT_COLOR }};
            --surface: #fff; --page: #f5f5f8; --radius: 1.1rem;
        }
        * { -webkit-tap-highlight-color: transparent; }
        body { font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif; color: var(--ink); background: var(--page); min-height: 100vh; }
        .wrap { max-width: 1200px; margin: 0 auto; padding: 0 1rem; }
        [hidden] { display: none !important; }

        /* Header: logo, search, Events | Communities, sign in */
        .top { position: sticky; top: 0; z-index: 30; background: rgba(255, 255, 255, .86); backdrop-filter: saturate(1.4) blur(14px); border-bottom: 1px solid var(--line); }
        .top-in { height: 4.25rem; display: flex; align-items: center; gap: 1rem; }
        .brand img { height: 2rem; width: auto; max-width: 9rem; object-fit: contain; display: block; }
        .top-search { flex: 1; max-width: 520px; position: relative; margin: 0 auto; }
        .top-search i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--ink-soft); font-size: .9rem; }
        .top-search input { width: 100%; height: 2.75rem; border-radius: 999px; border: 1px solid var(--line); background: #f1f2f6; padding: 0 1rem 0 2.6rem; font-size: .95rem; outline: none; transition: background .15s, border-color .15s, box-shadow .15s; }
        .top-search input:focus { background: #fff; border-color: color-mix(in srgb, var(--accent) 50%, transparent); box-shadow: 0 0 0 4px color-mix(in srgb, var(--accent) 12%, transparent); }
        .switch { display: inline-flex; padding: .25rem; gap: .2rem; border-radius: 999px; background: #f1f2f6; }
        .switch a { border-radius: 999px; padding: .4rem .9rem; font-weight: 600; font-size: .88rem; color: var(--ink-soft); text-decoration: none; white-space: nowrap; }
        .switch a.on { background: var(--surface); color: var(--ink); box-shadow: 0 1px 4px rgba(20, 22, 35, .12); }
        .pill-btn { display: inline-flex; align-items: center; gap: .45rem; border-radius: 999px; padding: .55rem 1.05rem; font-weight: 600; font-size: .9rem; text-decoration: none; border: 1px solid var(--line); background: var(--surface); color: var(--ink); white-space: nowrap; }
        .pill-btn:hover { border-color: rgba(20, 22, 35, .22); color: var(--ink); }
        .pill-btn.solid { background: var(--ink); color: #fff; border-color: var(--ink); }
        .pill-btn.solid:hover { color: #fff; opacity: .9; }
        @media (max-width: 767.98px) {
            .top-in { flex-wrap: wrap; height: auto; padding-top: .7rem; padding-bottom: .7rem; row-gap: .6rem; }
            .top-search { order: 3; flex-basis: 100%; max-width: none; }
            .top .switch { margin-left: auto; }
        }
        @media (max-width: 575.98px) {
            .top-in { column-gap: .5rem; }
            .brand img { height: 1.6rem; max-width: 6rem; }
            .switch a { padding: .35rem .65rem; font-size: .82rem; }
            .top .pill-btn { padding: .45rem .8rem; font-size: .84rem; }
        }

        /* Featured banner: one slide per event, swipe / arrows / dots */
        .feature { position: relative; margin: 1.5rem 0 .5rem; }
        .feature-track { display: flex; gap: 1rem; overflow-x: auto; scroll-snap-type: x mandatory; scrollbar-width: none; border-radius: 1.5rem; }
        .feature-track::-webkit-scrollbar { display: none; }
        .slide { position: relative; flex: 0 0 100%; scroll-snap-align: center; display: flex; flex-direction: row-reverse; border-radius: 1.5rem; overflow: hidden; color: #fff; text-decoration: none; background: linear-gradient(rgba(10, 10, 20, .35), rgba(10, 10, 20, .35)), linear-gradient(135deg, var(--from), var(--to)); }
        .slide:hover { color: #fff; }
        /* The cover, 16:9 (4:3 on phones), the words beside it (below it on a narrow screen). */
        .slide-pic { position: relative; overflow: hidden; flex: 0 0 64%; align-self: center; aspect-ratio: 16 / 9; display: grid; place-items: center; }
        .slide-pic img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .slide-art { text-align: center; opacity: .95; }
        .slide-art-month { display: block; font-size: 1rem; font-weight: 700; letter-spacing: .2em; text-transform: uppercase; }
        .slide-art-day { display: block; font-size: clamp(4rem, 10vw, 8rem); font-weight: 800; line-height: .95; letter-spacing: -.04em; }
        .slide-in { flex: 1 1 0; min-width: 0; padding: clamp(1.25rem, 3vw, 2.5rem); display: flex; flex-direction: column; justify-content: center; gap: .55rem; }
        .slide-kicker { font-size: .78rem; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; opacity: .85; }
        .slide-title { font-size: clamp(1.6rem, 3.4vw, 2.75rem); font-weight: 800; letter-spacing: -.03em; line-height: 1.05; margin: 0; }
        .slide-meta { display: flex; flex-wrap: wrap; gap: .3rem 1.1rem; font-size: .95rem; opacity: .92; }
        .slide-meta i { width: 1rem; text-align: center; opacity: .85; }
        .slide-foot { display: flex; align-items: center; gap: 1rem; margin-top: .5rem; }
        .slide-btn { display: inline-flex; align-items: center; gap: .5rem; background: #fff; color: var(--ink); border-radius: 999px; padding: .7rem 1.3rem; font-weight: 700; font-size: .95rem; }
        .slide-price { font-weight: 700; font-size: 1.05rem; }
        .feature-nav { position: absolute; top: calc(50% - 1rem); transform: translateY(-50%); width: 2.75rem; height: 2.75rem; border-radius: 50%; border: 0; background: rgba(255, 255, 255, .92); color: var(--ink); box-shadow: 0 6px 20px rgba(0, 0, 0, .18); z-index: 2; }
        .feature-nav.prev { left: -1.1rem; } .feature-nav.next { right: -1.1rem; }
        .dots { display: flex; justify-content: center; gap: .45rem; padding: .9rem 0 0; }
        .dots button { width: .5rem; height: .5rem; border-radius: 999px; border: 0; background: rgba(20, 22, 35, .2); padding: 0; transition: width .2s, background .2s; }
        .dots button.on { width: 1.6rem; background: var(--ink); }
        @media (max-width: 1240px) { .feature-nav.prev { left: .6rem; } .feature-nav.next { right: .6rem; } .slide-in { padding-left: 4rem; } }
        @media (max-width: 991.98px) {
            .slide { flex-direction: column; }
            .slide-pic { flex: none; width: 100%; }
            .slide-in { flex: 1 1 auto; padding: 1.25rem; }
        }
        @media (max-width: 767.98px) { .feature-nav { display: none; } }
        @media (max-width: 575.98px) { .slide-pic { aspect-ratio: 4 / 3; } }

        /* Rows: a title, "See all", arrows; cards scroll sideways */
        .row-sec { padding: 2rem 0 .25rem; }
        .row-head { display: flex; align-items: center; gap: .75rem; margin-bottom: 1rem; }
        .row-head h2 { font-size: clamp(1.25rem, 2.4vw, 1.6rem); font-weight: 800; letter-spacing: -.02em; margin: 0; }
        .row-head .see-all { margin-left: auto; font-weight: 600; font-size: .9rem; color: var(--accent); text-decoration: none; white-space: nowrap; }
        .row-arrows { display: flex; gap: .4rem; }
        .row-arrows button { width: 2.2rem; height: 2.2rem; border-radius: 50%; border: 1px solid var(--line); background: var(--surface); color: var(--ink); }
        .row-arrows button:disabled { opacity: .35; }
        @media (max-width: 767.98px) { .row-arrows { display: none !important; } }
        .track { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(200px, 232px); gap: 1rem; overflow-x: auto; scroll-snap-type: x proximity; scrollbar-width: none; padding: .25rem .1rem 1rem; margin: 0 -.1rem; }
        .track::-webkit-scrollbar { display: none; }
        .track > * { scroll-snap-align: start; }
        @media (max-width: 575.98px) { .track { grid-auto-columns: 62%; margin: 0 -1rem; padding-left: 1rem; padding-right: 1rem; scroll-padding-left: 1rem; } }

        /* Event card: picture on top, details below, price at the foot; one card */
        .pc { display: flex; flex-direction: column; min-width: 0; height: 100%; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); overflow: hidden; color: inherit; text-decoration: none; box-shadow: 0 1px 3px rgba(20, 22, 35, .05); transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease; }
        .pc:hover { color: inherit; transform: translateY(-4px); box-shadow: 0 18px 40px rgba(20, 22, 35, .13); border-color: transparent; }
        .pc:focus-visible { outline: 3px solid color-mix(in srgb, var(--accent) 45%, transparent); outline-offset: 3px; }
        .pc.is-past { opacity: .72; }
        .pc-poster { position: relative; aspect-ratio: 4 / 3; overflow: hidden; background: linear-gradient(150deg, var(--from), var(--to)); }
        .pc-poster img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .4s ease; }
        .pc:hover .pc-poster img { transform: scale(1.04); }
        .pc-art { position: absolute; inset: 0; display: flex; align-items: flex-end; padding: .85rem 1rem; background: radial-gradient(90% 90% at 100% 0%, rgba(255, 255, 255, .25), transparent 60%), radial-gradient(70% 70% at 0% 100%, rgba(0, 0, 0, .18), transparent 70%); }
        .pc-art-icon { position: absolute; right: -.4rem; bottom: -.9rem; font-size: 6.5rem; color: rgba(255, 255, 255, .16); transform: rotate(-12deg); }
        .pc-art-org { position: relative; color: rgba(255, 255, 255, .92); font-size: .72rem; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; line-height: 1.3; max-width: 80%; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .pc-date { position: absolute; top: .7rem; left: .7rem; background: #fff; border-radius: .7rem; padding: .3rem .55rem; text-align: center; line-height: 1; box-shadow: 0 4px 12px rgba(0, 0, 0, .12); }
        .pc-date-day { display: block; font-size: 1.15rem; font-weight: 800; color: var(--ink); }
        .pc-date-month { display: block; font-size: .62rem; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--from); margin-top: .15rem; }
        .pc-tags { position: absolute; top: .7rem; right: .7rem; display: flex; flex-direction: column; align-items: flex-end; gap: .35rem; }
        .pc-tag { display: inline-flex; align-items: center; gap: .3rem; padding: .25rem .55rem; border-radius: 999px; font-size: .72rem; font-weight: 700; background: rgba(255, 255, 255, .94); color: var(--ink); }
        .pc-tag-ok { background: #e7f8ee; color: #136c3a; }
        .pc-tag-dark { background: rgba(20, 22, 35, .85); color: #fff; }
        .pc-body { flex: 1; padding: .85rem 1rem 0; display: flex; flex-direction: column; gap: .3rem; }
        .pc-when { font-size: .74rem; font-weight: 700; color: var(--from); text-transform: uppercase; letter-spacing: .04em; }
        .pc-title { font-size: 1.02rem; font-weight: 700; line-height: 1.3; margin: 0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .pc-where { color: var(--ink-soft); font-size: .84rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pc-where i { width: .9rem; text-align: center; font-size: .8rem; opacity: .8; }
        .pc-foot { margin: auto -1rem 0; padding: .7rem 1rem .8rem; border-top: 1px dashed var(--line); display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin-top: auto; }
        .pc-body > .pc-where { margin-bottom: .75rem; }
        .pc-price { font-size: .92rem; font-weight: 800; color: var(--ink); }
        .pc-go { width: 1.9rem; height: 1.9rem; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: .78rem; background: color-mix(in srgb, var(--from) 10%, #fff); color: var(--from); transition: background .2s, color .2s; }
        .pc:hover .pc-go { background: var(--from); color: #fff; }

        /* Community card in a row */
        .cc { display: flex; flex-direction: column; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); overflow: hidden; color: inherit; text-decoration: none; transition: transform .2s ease, box-shadow .2s ease; }
        .cc:hover { transform: translateY(-4px); box-shadow: 0 18px 36px rgba(20, 22, 35, .12); color: inherit; }
        .cc-band { position: relative; overflow: hidden; aspect-ratio: 3 / 1; background: linear-gradient(135deg, var(--from), var(--to)); }
        .cc-band img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .cc-body { position: relative; padding: 1.9rem .95rem 1rem; display: flex; flex-direction: column; gap: .25rem; }
        .cc-logo { position: absolute; top: -1.6rem; left: .95rem; width: 3.2rem; height: 3.2rem; border-radius: .85rem; background: #fff; padding: .18rem; box-shadow: 0 4px 12px rgba(20, 22, 35, .14); }
        .cc-logo img, .cc-logo span { width: 100%; height: 100%; border-radius: .7rem; object-fit: cover; display: flex; align-items: center; justify-content: center; color: #fff; font-weight: 800; background: linear-gradient(135deg, var(--from), var(--to)); }
        .cc-name { font-weight: 700; font-size: .98rem; margin: 0; }
        .cc-sum { color: var(--ink-soft); font-size: .84rem; line-height: 1.4; margin: 0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .cc-member { font-size: .75rem; font-weight: 700; color: #136c3a; }

        /* All events: title, filters, grid */
        .all { padding: 2.25rem 0 0; scroll-margin-top: 5rem; }
        .all-head { display: flex; align-items: baseline; gap: 1rem; flex-wrap: wrap; }
        .all-head h1, .all-head h2 { font-size: clamp(1.5rem, 3vw, 2rem); font-weight: 800; letter-spacing: -.03em; margin: 0; }
        .count { color: var(--ink-soft); font-size: .9rem; }
        .filters { display: flex; flex-wrap: wrap; gap: .5rem .75rem; align-items: center; padding: 1rem 0 .5rem; }
        .seg { display: inline-flex; padding: .25rem; gap: .2rem; border-radius: 999px; background: rgba(20, 22, 35, .06); }
        .chip { border: 0; background: transparent; border-radius: 999px; padding: .42rem .9rem; font-weight: 600; font-size: .86rem; color: var(--ink-soft); white-space: nowrap; }
        .chip.on { background: var(--surface); color: var(--ink); box-shadow: 0 1px 4px rgba(20, 22, 35, .12); }
        @media (max-width: 575.98px) {
            .filters { flex-wrap: nowrap; overflow-x: auto; scrollbar-width: none; margin: 0 -1rem; padding-left: 1rem; padding-right: 1rem; }
            .filters::-webkit-scrollbar { display: none; }
        }
        /* Event rows and All events on a phone: one card in the middle, the ones beside it
           smaller and behind it (the script sets each card's size from where it is). */
        @media (max-width: 575.98px) {
            .track.flow { position: relative; grid-auto-columns: 100%; gap: .85rem; padding: .75rem 21% 1.5rem; scroll-padding: 0 21%; scroll-snap-type: x mandatory; }
            .track.flow > * { scroll-snap-align: center; will-change: transform; position: relative; transition: transform .12s linear, box-shadow .3s ease; }
            .track.flow > .pc { box-shadow: 0 8px 18px -8px rgba(20, 22, 35, .22); }
            .track.flow > .pc.is-mid { box-shadow: 0 24px 48px -12px rgba(76, 29, 149, .35), 0 8px 16px -6px rgba(20, 22, 35, .14); border-color: transparent; }
        }
        .all .track { padding-bottom: 2rem; }

        /* Loading placeholders, empty state, load more */
        .ph-poster { aspect-ratio: 4 / 3; border-radius: var(--radius); }
        .ph-line { height: .75rem; margin-top: .7rem; border-radius: .4rem; }
        .ph-poster, .ph-line { background: linear-gradient(90deg, #e9ebf0 25%, #f4f5f8 50%, #e9ebf0 75%); background-size: 200% 100%; animation: shimmer 1.2s infinite linear; }
        @keyframes shimmer { to { background-position: -200% 0; } }
        @media (prefers-reduced-motion: reduce) { .ph-poster, .ph-line { animation: none; } .pc, .pc-poster img, .cc { transition: none; } }
        .empty { text-align: center; padding: 3.5rem 1rem; color: var(--ink-soft); }
        .empty .empty-icon { width: 4rem; height: 4rem; border-radius: 1.2rem; display: inline-flex; align-items: center; justify-content: center; font-size: 1.5rem; background: color-mix(in srgb, var(--accent) 10%, #fff); color: var(--accent); margin-bottom: 1rem; }
        .empty h3 { font-size: 1.15rem; font-weight: 700; color: var(--ink); }
        .more { display: flex; justify-content: center; padding: 0 0 3rem; }
        .foot { border-top: 1px solid var(--line); padding: 1.5rem 0 2rem; color: var(--ink-soft); font-size: .85rem; margin-top: 1rem; }
    </style>
</head>
<body>
<header class="top">
    <div class="wrap top-in">
        <a class="brand" href="{{ url('/') }}"><img src="{{ \Iquesters\UserInterface\Support\Assets::logoUrl() }}" alt="{{ $appName }}"></a>
        <form class="top-search" role="search" action="{{ route('events.explore') }}" method="GET" id="ev-search-form">
            <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" id="ev-q" value="{{ $filters['q'] ?? '' }}" placeholder="Search events, places or organisers" aria-label="Search events" autocomplete="off" enterkeyhint="search">
        </form>
        @if ($communitiesUrl)
            <nav class="switch" aria-label="Explore">
                <a href="{{ route('events.explore') }}" class="on" aria-current="page">Events</a>
                <a href="{{ $communitiesUrl }}">Communities</a>
            </nav>
        @endif
        @if ($signedIn)
            <a class="pill-btn" href="{{ route('events.index') }}" aria-label="My events"><i class="far fa-calendar-check"></i> <span class="d-none d-sm-inline">My events</span></a>
        @elseif ($signInUrl)
            <a class="pill-btn solid" href="{{ $signInUrl }}">Sign in</a>
        @endif
    </div>
</header>

<main class="wrap">
    {{-- Featured: the next few events, big. --}}
    @if (count($featured))
        <section class="feature" aria-roledescription="carousel" aria-label="Featured events">
            <div class="feature-track" id="feature-track">
                @foreach ($featured as $i => $f)
                    <a class="slide" href="{{ $f['url'] }}" style="--from: {{ $f['colors']['from'] }}; --to: {{ $f['colors']['to'] }};"
                       aria-roledescription="slide" aria-label="{{ $i + 1 }} of {{ count($featured) }}: {{ $f['title'] }}">
                        <span class="slide-pic">
                            @if ($f['cover_url'])
                                <img src="{{ $f['cover_url'] }}" alt="" @if ($i > 0) loading="lazy" @endif>
                            @else
                                <span class="slide-art" aria-hidden="true">
                                    <span class="slide-art-month">{{ $f['month_label'] }}</span>
                                    <span class="slide-art-day">{{ $f['day_label'] }}</span>
                                </span>
                            @endif
                        </span>
                        <span class="slide-in">
                            <span class="slide-kicker">{{ $f['organisation']['name'] ?? 'Featured' }}</span>
                            <span class="slide-title" role="heading" aria-level="2">{{ $f['title'] }}</span>
                            <span class="slide-meta">
                                <span><i class="far fa-calendar"></i> <time datetime="{{ $f['starts_at'] }}" @unless ($knowsViewer) data-local="daytime" @endunless>{{ $f['when_label'] }}</time></span>
                                <span><i class="fas {{ $f['location_type'] === 'online' ? 'fa-video' : 'fa-location-dot' }}"></i> {{ $f['where_label'] }}</span>
                            </span>
                            <span class="slide-foot">
                                <span class="slide-btn">{{ $cta($f) }} <i class="fas fa-arrow-right"></i></span>
                                <span class="slide-price">{{ $f['price_label'] }}</span>
                            </span>
                        </span>
                    </a>
                @endforeach
            </div>
            @if (count($featured) > 1)
                <button type="button" class="feature-nav prev" data-dir="-1" aria-label="Previous"><i class="fas fa-chevron-left"></i></button>
                <button type="button" class="feature-nav next" data-dir="1" aria-label="Next"><i class="fas fa-chevron-right"></i></button>
                <div class="dots" id="feature-dots">
                    @foreach ($featured as $i => $f)
                        <button type="button" class="{{ $i === 0 ? 'on' : '' }}" data-i="{{ $i }}" aria-label="Show {{ $i + 1 }}"></button>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    {{-- Rows: each only when it has something. --}}
    @foreach ([
        ['This week', $week, route('events.explore', ['when' => 'week']).'#all'],
        ['From your communities', $mine, null],
    ] as [$title, $items, $seeAll])
        @if (count($items))
            <section class="row-sec" aria-label="{{ $title }}">
                <div class="row-head">
                    <h2>{{ $title }}</h2>
                    @if ($seeAll)<a class="see-all" href="{{ $seeAll }}">See all</a>@endif
                    <div class="row-arrows" @unless ($seeAll) style="margin-left:auto" @endunless><button type="button" data-dir="-1" aria-label="Back"><i class="fas fa-chevron-left"></i></button><button type="button" data-dir="1" aria-label="More"><i class="fas fa-chevron-right"></i></button></div>
                </div>
                <div class="track flow">
                    @foreach ($items as $card)
                        @include('event::public.partials.event-card', ['card' => $card])
                    @endforeach
                </div>
            </section>
        @endif
    @endforeach

    {{-- All events: the grid, with the search and filters. --}}
    <section class="all row-sec" id="all" aria-label="All events">
        <div class="all-head">
            @if ($home)<h2>All events</h2>@else<h1>{{ ! empty($filters['q']) ? 'Results for “'.$filters['q'].'”' : 'Events' }}</h1>@endif
            <span class="count" id="ev-count" aria-live="polite">{{ $countText($total) }}</span>
            <div class="row-arrows" style="margin-left:auto"><button type="button" data-dir="-1" aria-label="Back"><i class="fas fa-chevron-left"></i></button><button type="button" data-dir="1" aria-label="More"><i class="fas fa-chevron-right"></i></button></div>
        </div>
        <div class="filters" id="ev-filters">
            @foreach ($chips as $name => $options)
                <div class="seg" role="radiogroup" aria-label="{{ ['when' => 'When', 'mode' => 'Where', 'price' => 'Price'][$name] }}">
                    @foreach ($options as $value => $label)
                        @php($on = ($name === 'when' ? $when : ($filters[$name] ?? '')) === $value)
                        <button type="button" class="chip {{ $on ? 'on' : '' }}" role="radio" aria-checked="{{ $on ? 'true' : 'false' }}" data-filter="{{ $name }}" data-value="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endforeach
        </div>

        <div class="track flow" id="ev-grid">
            @foreach ($cards as $card)
                @include('event::public.partials.event-card', ['card' => $card])
            @endforeach
        </div>

        <div class="empty" id="ev-empty" @if (count($cards)) hidden @endif>
            <div class="empty-icon"><i class="far fa-calendar"></i></div>
            <h3 id="ev-empty-title">{{ ! empty($filters['q']) || ! empty($filters['mode']) || ! empty($filters['price']) ? 'No events match' : ($when === 'past' ? 'No past events yet' : 'No events coming up') }}</h3>
            <p id="ev-empty-text">{{ ! empty($filters['q']) || ! empty($filters['mode']) || ! empty($filters['price']) ? 'Try another search, or clear the filters.' : 'Check back soon.' }}</p>
        </div>

        {{-- More cards come when the row is scrolled near its end; the button is for keyboards and screen readers. --}}
        <div class="more visually-hidden-focusable" id="ev-more" @unless ($hasMore) hidden @endunless>
            <button type="button" class="pill-btn" id="ev-more-btn">Load more</button>
        </div>
    </section>

    {{-- Communities to join (the organisation module's public list). --}}
    @if (count($communities))
        <section class="row-sec" aria-label="Communities to join">
            <div class="row-head">
                <h2>Communities to join</h2>
                @if ($communitiesUrl)<a class="see-all" href="{{ $communitiesUrl }}">See all</a>@endif
                <div class="row-arrows"><button type="button" data-dir="-1" aria-label="Back"><i class="fas fa-chevron-left"></i></button><button type="button" data-dir="1" aria-label="More"><i class="fas fa-chevron-right"></i></button></div>
            </div>
            <div class="track">
                @foreach ($communities as $co)
                    <a class="cc" href="{{ $co['url'] }}" style="--from: {{ $co['colors']['from'] }}; --to: {{ $co['colors']['to'] }};">
                        <div class="cc-band">@if ($co['cover_url'])<img src="{{ $co['cover_url'] }}" alt="" loading="lazy">@endif</div>
                        <div class="cc-body">
                            <div class="cc-logo">@if ($co['logo_url'])<img src="{{ $co['logo_url'] }}" alt="">@else<span>{{ mb_substr($co['name'], 0, 1) }}</span>@endif</div>
                            <h3 class="cc-name">{{ $co['name'] }}</h3>
                            @if ($co['summary'])<p class="cc-sum">{{ $co['summary'] }}</p>@endif
                            @if ($co['member'])<span class="cc-member"><i class="fas fa-check"></i> You're a member</span>@endif
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if (count($past))
        <section class="row-sec" aria-label="Past events">
            <div class="row-head">
                <h2>Past events</h2>
                <a class="see-all" href="{{ route('events.explore', ['when' => 'past']) }}#all">See all</a>
                <div class="row-arrows"><button type="button" data-dir="-1" aria-label="Back"><i class="fas fa-chevron-left"></i></button><button type="button" data-dir="1" aria-label="More"><i class="fas fa-chevron-right"></i></button></div>
            </div>
            <div class="track flow">
                @foreach ($past as $card)
                    @include('event::public.partials.event-card', ['card' => $card])
                @endforeach
            </div>
        </section>
    @endif
</main>

<footer class="foot">
    <div class="wrap">© {{ now()->year }} {{ $appName }}</div>
</footer>

<template id="ev-card-template">@include('event::public.partials.event-card', ['card' => null])</template>

<script>
(function () {
    // ---- Featured banner: arrows, dots, swipe (native scrolling); it moves on by itself ----
    const track = document.getElementById('feature-track');
    if (track && track.children.length > 1) {
        const slides = Array.from(track.children);
        const dots = Array.from(document.querySelectorAll('#feature-dots button'));
        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const step = () => track.clientWidth + 16; // a slide and the gap
        const current = () => Math.round(track.scrollLeft / step());
        const go = (i) => track.scrollTo({ left: ((i + slides.length) % slides.length) * step(), behavior: reduce ? 'auto' : 'smooth' });
        document.querySelectorAll('.feature-nav').forEach((b) => b.addEventListener('click', () => go(current() + Number(b.dataset.dir))));
        dots.forEach((d) => d.addEventListener('click', () => go(Number(d.dataset.i))));
        track.addEventListener('scroll', () => { const i = current(); dots.forEach((d, j) => d.classList.toggle('on', j === i)); }, { passive: true });
        // Every 6 seconds; not while the pointer or focus is on it, after a swipe, or with the tab hidden.
        let paused = false;
        const section = track.parentElement;
        section.addEventListener('mouseenter', () => { paused = true; });
        section.addEventListener('mouseleave', () => { paused = false; });
        section.addEventListener('focusin', () => { paused = true; });
        section.addEventListener('focusout', () => { paused = false; });
        track.addEventListener('touchstart', () => { paused = true; }, { passive: true });
        if (!reduce) setInterval(() => { if (!paused && !document.hidden) go(current() + 1); }, 6000);
    }

    // ---- Rows: the arrows scroll by about a screenful ----
    document.querySelectorAll('.row-sec').forEach((sec) => {
        const t = sec.querySelector('.track');
        const [back, fwd] = sec.querySelectorAll('.row-arrows button');
        if (!t || !back) return;
        const update = () => { back.disabled = t.scrollLeft < 8; fwd.disabled = t.scrollLeft + t.clientWidth >= t.scrollWidth - 8; };
        [back, fwd].forEach((b) => b.addEventListener('click', () => t.scrollBy({ left: Number(b.dataset.dir) * t.clientWidth * 0.85, behavior: 'smooth' })));
        t.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        new MutationObserver(update).observe(t, { childList: true });
        update();
    });

    // ---- Phone: the card in the middle full size, the ones beside it smaller, behind ----
    const phone = window.matchMedia('(max-width: 575.98px)');
    const shape = (t) => {
        const mid = t.scrollLeft + t.clientWidth / 2;
        Array.from(t.children).forEach((el) => {
            if (!phone.matches) { el.style.transform = el.style.zIndex = ''; el.classList.remove('is-mid'); return; }
            const d = Math.max(-1.6, Math.min(1.6, (el.offsetLeft + el.offsetWidth / 2 - mid) / el.offsetWidth));
            const a = Math.min(Math.abs(d), 1);
            // As it is swiped: the one coming to the middle grows, the one leaving shrinks (no
            // darkening; the depth is the size and the shadow).
            el.style.transform = 'scale(' + (1 - 0.13 * a) + ')';
            el.style.zIndex = String(10 - Math.round(a * 3));
            el.classList.toggle('is-mid', a < 0.35);
        });
    };
    // ---- Phone: the rows go round (after the last card comes the first again) ----
    // A copy of the cards before and after them; when a swipe ends on a copy, the row moves
    // without a jump to the same real card. Not on All events while it has more pages to load.
    const centre = (t, el) => el.offsetLeft + el.offsetWidth / 2 - t.clientWidth / 2;
    const loopify = (t) => {
        const real = Array.from(t.children).filter((c) => !c.dataset.clone);
        const growing = t.id === 'ev-grid' && !document.getElementById('ev-more').hidden;
        if (!phone.matches || real.length < 2 || growing) {
            if (t.querySelector('[data-clone]')) { t.querySelectorAll('[data-clone]').forEach((c) => c.remove()); delete t.dataset.looped; }
            return;
        }
        if (t.dataset.looped === String(real.length) && t.querySelector('[data-clone]')) return;
        t.querySelectorAll('[data-clone]').forEach((c) => c.remove());
        const copy = () => real.map((c) => { const k = c.cloneNode(true); k.dataset.clone = '1'; k.setAttribute('aria-hidden', 'true'); k.tabIndex = -1; return k; });
        t.prepend(...copy());
        t.append(...copy());
        t.dataset.looped = String(real.length);
        t.style.scrollSnapType = 'none';
        t.scrollLeft = centre(t, real[0]);
        t.style.scrollSnapType = '';
    };
    const settle = (t) => {
        if (!t.dataset.looped) return;
        const mid = t.scrollLeft + t.clientWidth / 2;
        const all = Array.from(t.children);
        const at = all.reduce((best, el) => Math.abs(el.offsetLeft + el.offsetWidth / 2 - mid) < Math.abs(best.offsetLeft + best.offsetWidth / 2 - mid) ? el : best, all[0]);
        if (!at.dataset.clone) return;
        const n = Number(t.dataset.looped);
        const real = all.filter((c) => !c.dataset.clone);
        const same = real[((all.indexOf(at) % n) + n) % n];
        t.style.scrollSnapType = 'none';
        t.scrollLeft = centre(t, same);
        t.style.scrollSnapType = '';
    };

    document.querySelectorAll('.track.flow').forEach((t) => {
        let frame = 0, still = 0;
        const again = () => { cancelAnimationFrame(frame); frame = requestAnimationFrame(() => shape(t)); };
        t.addEventListener('scroll', () => {
            again();
            // When the swipe has stopped ('scrollend' where the browser has it, else a pause).
            clearTimeout(still);
            still = setTimeout(() => settle(t), 140);
        }, { passive: true });
        t.addEventListener('scrollend', () => { clearTimeout(still); settle(t); });
        window.addEventListener('resize', () => { loopify(t); again(); });
        new MutationObserver(() => { loopify(t); again(); }).observe(t, { childList: true });
        loopify(t);
        // A tap on a card beside the middle brings it to the middle; a tap on the middle one opens it.
        t.addEventListener('click', (e) => {
            const el = e.target.closest('.pc');
            if (!phone.matches || !el) return;
            const off = el.offsetLeft + el.offsetWidth / 2 - (t.scrollLeft + t.clientWidth / 2);
            if (Math.abs(off) > el.offsetWidth * 0.3) { e.preventDefault(); t.scrollBy({ left: off, behavior: 'smooth' }); }
        });
        shape(t);
    });

    // ---- All events: search, filters, Load more (the public API) ----
    const api = @json($apiUrl);
    const grid = document.getElementById('ev-grid');
    const template = document.getElementById('ev-card-template');
    const count = document.getElementById('ev-count');
    const empty = document.getElementById('ev-empty');
    const more = document.getElementById('ev-more');
    const moreBtn = document.getElementById('ev-more-btn');
    const q = document.getElementById('ev-q');
    const all = document.getElementById('all');

    // What is shown: kept in the address, so a link or a reload shows the same list.
    const state = Object.assign({ q: '', when: 'upcoming', mode: '', price: '' }, @json((object) $filters));
    let page = 1, loading = null;

    const show = (el, on) => { el.hidden = !on; };
    const set = (root, f, fn) => root.querySelectorAll('[data-f="' + f + '"]').forEach(fn);

    /** A card from the API's data, in the same markup as the server's (the <template>). */
    function card(c) {
        const node = template.content.firstElementChild.cloneNode(true);
        node.href = c.url;
        node.classList.toggle('is-past', !!c.past);
        node.style.setProperty('--from', c.colors.from);
        node.style.setProperty('--to', c.colors.to);
        set(node, 'cover', (el) => { if (c.cover_url) { el.src = c.cover_url; show(el, true); } });
        set(node, 'art', (el) => show(el, !c.cover_url));
        set(node, 'art-org', (el) => { el.textContent = (c.organisation && c.organisation.name) || ''; });
        set(node, 'art-icon', (el) => { el.className = 'fas pc-art-icon ' + (c.location_type === 'online' ? 'fa-video' : 'fa-calendar-day'); });
        set(node, 'month', (el) => { el.textContent = c.month_label; });
        set(node, 'day', (el) => { el.textContent = c.day_label; });
        set(node, 'cancelled', (el) => show(el, !!c.cancelled));
        set(node, 'registered', (el) => show(el, !!c.registered && !c.to_pay));
        set(node, 'to-pay', (el) => show(el, !!c.to_pay));
        set(node, 'members', (el) => show(el, c.visibility === 'members'));
        set(node, 'when', (el) => { el.setAttribute('datetime', c.starts_at); el.textContent = c.when_label; });
        set(node, 'title', (el) => { el.textContent = c.title; });
        set(node, 'where-icon', (el) => { el.className = 'fas ' + (c.location_type === 'online' ? 'fa-video' : 'fa-location-dot'); });
        set(node, 'where', (el) => { el.textContent = c.where_label; });
        set(node, 'price', (el) => { el.textContent = c.price_label; });
        return node;
    }

    function placeholders(n) {
        const frag = document.createDocumentFragment();
        for (let i = 0; i < n; i++) {
            const ph = document.createElement('div');
            ph.setAttribute('aria-hidden', 'true');
            ph.innerHTML = '<div class="ph-poster"></div><div class="ph-line" style="width:45%"></div><div class="ph-line"></div><div class="ph-line" style="width:70%"></div>';
            frag.appendChild(ph);
        }
        return frag;
    }

    function params(p) {
        const s = new URLSearchParams();
        Object.entries(state).forEach(([k, v]) => { if (v && !(k === 'when' && v === 'upcoming')) s.set(k, v); });
        if (p) s.set('page', p);
        return s;
    }

    async function load(append) {
        if (loading) loading.abort();
        loading = new AbortController();
        const want = append ? page + 1 : 1;
        if (!append) {
            grid.replaceChildren(placeholders(4));
            show(empty, false);
            history.replaceState(null, '', location.pathname + (params().toString() ? '?' + params() : '') + '#all');
        } else {
            moreBtn.disabled = true;
            moreBtn.textContent = 'Loading…';
        }
        try {
            const res = await fetch(api + '?' + params(want), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: loading.signal,
            });
            const body = await res.json();
            const schema = body.response_schema || {};
            const items = schema.data || [];
            const pg = (schema.meta && schema.meta.pagination) || {};
            if (!append) grid.replaceChildren();
            items.forEach((c) => grid.appendChild(card(c)));
            page = want;
            const total = pg.total || 0;
            count.textContent = total === 1 ? '1 event' : total + ' events';
            const filtered = state.q || state.mode || state.price;
            document.getElementById('ev-empty-title').textContent = filtered ? 'No events match' : (state.when === 'past' ? 'No past events yet' : 'No events coming up');
            document.getElementById('ev-empty-text').textContent = filtered ? 'Try another search, or clear the filters.' : 'Check back soon.';
            show(empty, grid.children.length === 0);
            show(more, !!pg.has_more);
            if (window.iqLocalTimeRun) window.iqLocalTimeRun();
        } catch (e) {
            if (e.name === 'AbortError') return;
            if (!append) grid.replaceChildren();
            show(empty, true);
            document.getElementById('ev-empty-title').textContent = 'Couldn’t load events';
            document.getElementById('ev-empty-text').textContent = 'Check your connection and try again.';
        } finally {
            moreBtn.disabled = false;
            moreBtn.textContent = 'Load more';
        }
    }

    // Searching from the header shows the results in All events.
    const toGrid = () => { const top = all.getBoundingClientRect().top; if (top > window.innerHeight * 0.6 || top < 0) all.scrollIntoView({ behavior: 'smooth', block: 'start' }); };

    document.getElementById('ev-filters').addEventListener('click', (e) => {
        const chip = e.target.closest('.chip');
        if (!chip || chip.classList.contains('on')) return;
        chip.parentElement.querySelectorAll('.chip').forEach((b) => { b.classList.remove('on'); b.setAttribute('aria-checked', 'false'); });
        chip.classList.add('on');
        chip.setAttribute('aria-checked', 'true');
        state[chip.dataset.filter] = chip.dataset.value;
        load(false);
    });

    let typing;
    q.addEventListener('input', () => {
        clearTimeout(typing);
        typing = setTimeout(() => { state.q = q.value.trim(); load(false); toGrid(); }, 350);
    });
    document.getElementById('ev-search-form').addEventListener('submit', (e) => {
        e.preventDefault();
        clearTimeout(typing);
        state.q = q.value.trim();
        load(false);
        toGrid();
        q.blur();
    });
    moreBtn.addEventListener('click', () => load(true));
    // One row: the next page comes when it is scrolled near its end.
    grid.addEventListener('scroll', () => {
        if (!more.hidden && !moreBtn.disabled && grid.scrollLeft + grid.clientWidth >= grid.scrollWidth - grid.clientWidth * 0.5) load(true);
    }, { passive: true });
})();
</script>
</body>
</html>
