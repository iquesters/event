<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;

/**
 * An organiser adds a session to an event's agenda: POST entity/store/event_agenda_sessions?event={uid}.
 * Changing and deleting one touches more tables: AgendaSessionRules.
 */
class AgendaSessionAddRules extends AgendaPageRules
{
    /** @var array<string, mixed> */
    private array $values = [];

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $action === 'create' && $this->manages($user, $this->named($input));
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $this->values = $this->schedule->sessionValues($this->event, null, $input);

        return $this->values + ['event_id' => $this->event->id, 'status' => EventAgendaSession::STATUS_PLANNED];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $this->say($history, 'agenda_session_created', $record, 'event_agenda_sessions',
            ['event' => $this->event->uid, 'starts_at' => $this->values['starts_at'], 'capacity' => $this->values['capacity']]);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Session added', ['event' => $this->event->uid, 'session' => $record->uid]);

        return new RecordAnswer(['uid' => $record->uid, 'redirect_url' => 'reload'], "{$record->title} added.");
    }
}
