@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Crew', $event->title]))

@section('content')
{{-- The crew dashboard of one event, made for a phone: a card for each of this person's duties. --}}
<div class="d-grid gap-3 mx-auto" style="grid-template-columns: minmax(0, 1fr); max-width: 640px;">
    <div>
        <div class="small text-muted">Crew</div>
        <h1 class="fs-5 mb-1">{{ $event->title }}</h1>
        <div class="small text-muted">{{ \Iquesters\Foundation\Support\LocalTime::show($event->starts_at, 'daytime') }}</div>
        @if ($event->place() !== '')
            <div class="small text-muted">{{ $event->place() }}</div>
        @endif
    </div>

    @foreach ($cards as $card)
        <a href="{{ $card['url'] }}" class="card border-0 shadow-sm text-decoration-none">
            <span class="card-body d-flex align-items-center gap-3">
                <i class="fas fa-fw fs-4 text-primary {{ $card['icon'] }}" aria-hidden="true"></i>
                <span class="flex-grow-1" style="min-width: 0;">
                    <span class="d-block fw-semibold">{{ $card['label'] }}</span>
                    <span class="d-block small text-muted">{{ $card['text'] }}</span>
                </span>
                <i class="fas fa-fw fa-chevron-right text-muted" aria-hidden="true"></i>
            </span>
        </a>
    @endforeach
</div>
@endsection
