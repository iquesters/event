@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Seats', $event->title]))

@section('content')
{{-- An event's seats at its venue: each zone, its rows, who sits where (hover a seat), what is left. --}}
<div class="d-grid gap-3" style="grid-template-columns: minmax(0, 1fr);">
    <a href="{{ route('events.manage.attendees', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> Attendees of {{ $event->title }}</a>
    <div>
        <h5 class="fs-6 mb-1">Seats at {{ $map['venue']['name'] ?? '' }}</h5>
        <p class="small text-muted mb-0">Stage at the top. Coloured: taken (point at one to see who). Grey with a cross: kept back. Seats kept for someone registering go back after {{ $map['hold_minutes'] }} minutes.</p>
    </div>

    @foreach ($map['zones'] as $zone)
        <div class="card border-0 shadow-sm">
            <div class="card-body small">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                    <div class="fw-semibold"><span class="d-inline-block rounded-circle me-1" style="width:.7rem;height:.7rem;background:{{ $zone['color'] }}"></span>{{ $zone['name'] }}@if ($zone['gate']) <span class="text-muted fw-normal">· {{ $zone['gate'] }}</span>@endif</div>
                    <div class="text-muted">{{ $zone['capacity'] - $zone['left'] }} of {{ $zone['capacity'] }} taken @if ($zone['tickets']) · {{ collect($zone['tickets'])->pluck('name')->implode(', ') }}@endif</div>
                </div>
                @if ($zone['numbered'])
                    <div class="overflow-auto">
                        @foreach ($zone['rows'] as $row)
                            @php($taken = array_flip($row['taken'] ?? []))
                            @php($blocked = array_flip($row['blocked'] ?? []))
                            <div class="d-flex align-items-center gap-1 mb-1 text-nowrap">
                                <span class="text-muted text-end" style="width:2rem">{{ $row['label'] }}</span>
                                @for ($n = 1; $n <= $row['count']; $n++)
                                    @php($who = $row['names'][$n] ?? null)
                                    <span class="d-inline-flex align-items-center justify-content-center rounded-1 border" title="{{ $row['label'].$n }}{{ $who ? ' · '.$who : '' }}"
                                          style="width:1.35rem;height:1.35rem;font-size:.6rem;{{ isset($taken[$n]) ? 'background:'.$zone['color'].';color:#fff;border-color:'.$zone['color'].' !important;' : (isset($blocked[$n]) ? 'background:#e9ecef;color:#adb5bd;' : '') }}">{{ isset($blocked[$n]) ? '×' : $n }}</span>
                                    @if (in_array($n, $zone['aisles'], true))<span style="width:.8rem"></span>@endif
                                @endfor
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="progress" role="progressbar" aria-label="{{ $zone['name'] }} taken" style="height:.6rem"><div class="progress-bar" style="width: {{ $zone['capacity'] ? round(100 * ($zone['capacity'] - $zone['left']) / $zone['capacity']) : 0 }}%; background: {{ $zone['color'] }}"></div></div>
                    <div class="text-muted mt-1">Open: no seat numbers.</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
@endsection
