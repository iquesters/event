@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make([$form->title, 'Results', $event->title]))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('What attendees said'))

@use('Iquesters\Event\Models\EventFeedbackQuestion')
@use('Iquesters\Event\Support\RatingStyle')

@section('content')
<div class="d-grid gap-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('events.manage.feedback.index', $event->uid) }}" class="small text-decoration-none"><i class="fas fa-fw fa-arrow-left"></i> {{ $event->title }} · {{ $form->title }}</a>
        <div class="d-flex gap-2">
            <a href="{{ route('events.manage.feedback.questions', $form->uid) }}" class="btn btn-sm btn-outline-secondary">Questions</a>
            <a href="{{ route('events.manage.feedback.poster', $form->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">QR poster</a>
            @if ($results['responses'] + $results['unfinished'] > 0)
                <a href="{{ route('events.manage.feedback.export', [$form->uid] + ($registered ? ['people' => 'registered'] : [])) }}" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-download"></i> CSV</a>
            @endif
        </div>
    </div>

    @if ($results['responses'] + $results['unfinished'] === 0)
        <div class="card border-0 shadow-sm"><div class="card-body text-muted small">No feedback yet. Print the QR poster for the venue, or share the form's link.</div></div>
    @else
        {{-- The whole form at a glance, and whose answers: anyone may answer, so everyone or only the people registered. --}}
        <div class="card border-0 shadow-sm">
            <div class="card-body d-flex flex-wrap align-items-center gap-4">
                <div class="d-flex align-items-center gap-3">
                    <span class="fb-overall">{{ $results['overall'] ?? '—' }}</span>
                    <div>
                        @if ($results['overall'] !== null)
                            <div class="fb-stars fs-4" style="--part: {{ $results['overall'] * 20 }}%" role="img" aria-label="{{ $results['overall'] }} of 5 stars">★★★★★</div>
                        @endif
                        <div class="small text-muted">Overall, of 5</div>
                    </div>
                </div>
                <div class="d-flex gap-4 fb-counts">
                    <div><div class="fs-4 fw-semibold lh-sm">{{ $results['responses'] }}</div><div class="small text-muted">Finished</div></div>
                    <div><div class="fs-4 fw-semibold lh-sm">{{ $results['unfinished'] }}</div><div class="small text-muted">Not finished</div></div>
                </div>
                <div class="btn-group btn-group-sm ms-md-auto" role="group" aria-label="Whose answers">
                    <a href="{{ route('events.manage.feedback.results', $form->uid) }}" class="btn btn-outline-secondary {{ $registered ? '' : 'active' }}" @unless ($registered) aria-current="true" @endunless>Everyone</a>
                    <a href="{{ route('events.manage.feedback.results', [$form->uid, 'people' => 'registered']) }}" class="btn btn-outline-secondary {{ $registered ? 'active' : '' }}" @if ($registered) aria-current="true" @endif>Registered only</a>
                </div>
            </div>
        </div>

        <div class="row g-3">
            @foreach ($results['questions'] as $row)
                @php($question = $row['question'])
                @php($share = fn (int $count) => $row['count'] ? (int) round($count / $row['count'] * 100) : 0)
                <div class="{{ $question->type === EventFeedbackQuestion::TYPE_TEXT ? 'col-12' : 'col-12 col-xl-6' }}">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="d-flex justify-content-between gap-3 mb-3">
                                <h6 class="fs-6 fw-semibold mb-0">{{ $question->title }}</h6>
                                <span class="small text-muted text-nowrap">{{ $row['count'] }} {{ \Illuminate\Support\Str::plural($question->type === EventFeedbackQuestion::TYPE_TEXT ? 'comment' : 'answer', $row['count']) }}</span>
                            </div>

                            @if ($row['count'] === 0)
                                <p class="small text-muted mb-0">Nobody answered this yet.</p>
                            @elseif ($question->type === EventFeedbackQuestion::TYPE_RATING)
                                @php($style = $question->ratingStyle())
                                <div class="d-flex align-items-center gap-4">
                                    <div class="fb-average">
                                        <div class="fs-1 fw-semibold lh-1">{{ $row['average'] }}</div>
                                        @if ($style === RatingStyle::STARS)
                                            <div class="fb-stars" style="--part: {{ $row['average'] * 20 }}%" aria-hidden="true">★★★★★</div>
                                        @elseif ($style !== RatingStyle::NUMBERS)
                                            <div class="{{ $style === RatingStyle::EMOJI ? 'fs-3 lh-sm' : 'small fw-semibold mt-1' }}">{{ RatingStyle::label($style, (int) round($row['average'])) }}</div>
                                        @endif
                                        <div class="small text-muted">of 5</div>
                                    </div>
                                    <div class="flex-grow-1 d-grid gap-1">
                                        @foreach ($row['spread'] as $rating => $count)
                                            <div class="d-flex align-items-center gap-2 small" title="{{ $count }} of {{ $row['count'] }} answers">
                                                <span class="{{ $style === RatingStyle::EMOJI ? 'fs-6 lh-1' : 'text-muted' }} text-nowrap" style="width: {{ $style === RatingStyle::WORDS ? 4.75 : 1.75 }}rem;">{{ $style === RatingStyle::STARS ? $rating.' ★' : RatingStyle::label($style, $rating) }}</span>
                                                <span class="fb-bar" role="img" aria-label="{{ $rating }} of 5: {{ $count }} {{ \Illuminate\Support\Str::plural('answer', $count) }}"><span style="width: {{ $share($count) }}%"></span></span>
                                                <span class="text-end" style="width: 2rem;">{{ $count }}</span>
                                                <span class="text-muted text-end" style="width: 2.75rem;">{{ $share($count) }}%</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @elseif ($question->type === EventFeedbackQuestion::TYPE_YES_NO)
                                <div class="fb-yes-no mb-2" aria-hidden="true">
                                    @if ($row['yes'])<span class="bg-success" style="flex: {{ $row['yes'] }}" title="Yes: {{ $row['yes'] }} of {{ $row['count'] }}"></span>@endif
                                    @if ($row['no'])<span class="bg-secondary bg-opacity-50" style="flex: {{ $row['no'] }}" title="No: {{ $row['no'] }} of {{ $row['count'] }}"></span>@endif
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span><i class="fas fa-fw fa-check text-success"></i> <span class="fw-semibold">Yes {{ $row['yes'] }}</span> <span class="small text-muted">{{ $share($row['yes']) }}%</span></span>
                                    <span><i class="fas fa-fw fa-xmark text-secondary"></i> <span class="fw-semibold">No {{ $row['no'] }}</span> <span class="small text-muted">{{ $share($row['no']) }}%</span></span>
                                </div>
                            @else
                                <div class="fb-comments">
                                    @foreach ($row['comments'] as $comment)
                                        <figure class="bg-body-tertiary rounded-3 p-3 mb-0">
                                            <blockquote class="mb-1" style="white-space: pre-line;">{{ $comment['text'] }}</blockquote>
                                            <figcaption class="small text-muted">{{ $comment['by'] }}</figcaption>
                                        </figure>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>

<style>
    @media (min-width: 768px) { .fb-counts { border-left: 1px solid var(--bs-border-color); padding-left: 1.5rem; } }
    .fb-overall { font-size: 3.5rem; font-weight: 600; line-height: 1; }
    /* Stars filled up to the average: 4.2 is four stars and a bit. */
    .fb-stars { display: inline-block; line-height: 1.2; letter-spacing: .05em; color: transparent; background: linear-gradient(90deg, #ffb400 var(--part), #dee2e6 var(--part)); -webkit-background-clip: text; background-clip: text; }
    .fb-average { width: 6rem; flex: none; text-align: center; }
    .fb-bar { flex: 1; height: .6rem; border-radius: 1rem; background: #f1f3f5; overflow: hidden; }
    .fb-bar > span { display: block; height: 100%; border-radius: 0 .25rem .25rem 0; background: #ffb400; }
    .fb-yes-no { display: flex; gap: 2px; height: .75rem; border-radius: 1rem; overflow: hidden; }
    .fb-comments { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr)); align-items: start; }
    @media print { .fb-stars, .fb-bar, .fb-yes-no { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
</style>
@endsection
