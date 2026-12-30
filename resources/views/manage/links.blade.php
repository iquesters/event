{{-- Record section (Manage events table), at the top: the event's other pages, each in a new tab. --}}
<div class="d-flex flex-wrap gap-2">
    <a href="{{ route('events.manage.attendees', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-users"></i> Attendees</a>
    @if ($crewUrl = \Iquesters\Event\Support\EventTables::crewUrl($event))
        <a href="{{ $crewUrl }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-people-group"></i> Crew</a>
    @endif
    <a href="{{ route('events.crew.show', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-arrow-up-right-from-square"></i> Crew page</a>
    <button type="button" class="btn btn-sm btn-outline-secondary" data-url="{{ route('events.crew.show', $event->uid) }}" onclick="navigator.clipboard.writeText(this.dataset.url).then(() => window.showSnackbar?.('Crew link copied', 'success'))"><i class="fas fa-fw fa-copy"></i> Copy crew link</button>
    @if ($event->is_paid)
        <a href="{{ route('events.manage.codes', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-ticket"></i> Free passes and codes</a>
    @endif
    @if (app(\Iquesters\Event\Services\EventSchedule::class)->isOn($event))
        <a href="{{ route('events.manage.schedule', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-calendar-days"></i> Days and sessions</a>
        <a href="{{ route('events.manage.agenda', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-stopwatch"></i> Run the agenda</a>
        @if ($event->status !== 'draft')
            <a href="{{ \Iquesters\Event\Support\AgendaLinkRules::url($event) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-tv"></i> Agenda screen</a>
        @endif
    @endif
    @if (app(\Iquesters\Event\Services\EventSeating::class)->isOn($event))
        <a href="{{ route('events.manage.seats', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-chair"></i> Seats</a>
    @endif
    @if (\Iquesters\Event\Support\EventFeatures::on($event, \Iquesters\Event\Support\EventFeatures::SCREENS))
        <a href="{{ route('events.manage.screen', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-display"></i> Screen and feedback wall</a>
    @endif
    @if ($event->status !== 'draft')
        <a href="{{ \Iquesters\Foundation\Support\PublicSite::route('events.show', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-eye"></i> Event page</a>
    @endif
    @if ($event->isPublic())
        <a href="{{ \Iquesters\Foundation\Support\PublicSite::route('events.public', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-globe"></i> Public page</a>
    @endif
    @if ($event->feedback_enabled)
        <a href="{{ route('events.manage.feedback.questions', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-list-check"></i> Feedback questions</a>
        <a href="{{ route('events.manage.feedback.results', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-star"></i> Feedback results</a>
        <a href="{{ route('events.manage.feedback.poster', $event->uid) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-qrcode"></i> QR poster</a>
    @endif
</div>
