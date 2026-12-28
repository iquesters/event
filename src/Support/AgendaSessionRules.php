<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Services\AgendaRun;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;

/**
 * An organiser changes or deletes a session on Days and sessions: the business entity
 * event-agenda-session (PUT, DELETE business-entity/update|delete/event-agenda-session/{uid}).
 * With the session go its metas (a new time is a new plan: no "was 11:30" any more) and, when its
 * seat limit is taken away, the seats people reserved.
 */
class AgendaSessionRules extends AgendaPageRules
{
    /** The business entity (database/business-entities). */
    public const SESSION = 'event-agenda-session';

    private int $freed = 0;

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return in_array($action, ['update', 'delete'], true)
            && $this->manages($user, EventAgendaSession::query()->where('uid', (string) $uid)->first()?->event);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $token = Validator::validate($input, ['agenda_token' => ['nullable', 'string', 'max:100']])['agenda_token'] ?? null;
        if ($action === 'update' && filled($token)) {
            $this->schedule->holdAgenda($this->event, $token, 'The agenda changed meanwhile. Open the session again.');
        }
        // Nobody reserves a seat there until this is saved.
        $session = EventAgendaSession::query()->where('uid', $uid)->lockForUpdate()->first() ?? throw new \RuntimeException('Record not found');
        if ($action === 'delete') {
            if ($why = $this->schedule->mayDelete($session)) {
                throw new RecordRefused($why, $why === AgendaRun::WAIT ? 'wait' : 'in_use');
            }

            return [];
        }

        $values = $this->schedule->sessionValues($this->event, $session, $input);
        // Its words (title, speakers, description) may name people: only that they changed.
        $this->compare($session, $values, ['day_id', 'room_id', 'starts_at', 'ends_at', 'capacity', 'is_fixed']);
        $payload = array_combine(array_map(fn (string $field) => 'session__'.$field, array_keys($values)), $values);

        if (! $this->schedule->sameTime($session->starts_at, $values['starts_at']) || ! $this->schedule->sameTime($session->ends_at, $values['ends_at'])) {
            foreach ($session->metas->whereIn('meta_key', [EventAgendaSession::META_PLANNED_STARTS_AT, EventAgendaSession::META_PLANNED_ENDS_AT]) as $meta) {
                $payload['meta']['session__'.$meta->meta_key] = null;
            }
        }
        // No limit any more: nothing to reserve.
        if ($values['capacity'] === null && ($reserved = $session->reservations()->pluck('id'))->isNotEmpty()) {
            $this->freed = $reserved->count();
            $payload['reservations'] = $reserved->map(fn (int $id) => ['id' => $id, 'remove' => true])->all();
        }

        return $payload;
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $details = ['event' => $this->event->uid];
        if ($action === 'delete') {
            $this->say($history, 'agenda_session_deleted', $record, 'event_agenda_sessions', $details);
        } else {
            $this->sayChanged($history, 'agenda_session_changed', $record, 'event_agenda_sessions', $details + ($this->freed ? ['reservations_removed' => $this->freed] : []));
        }
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo($action === 'delete' ? 'Session deleted' : 'Session changed', ['event' => $this->event->uid, 'session' => $record->uid, 'by' => auth()->id()]);

        return $action === 'delete'
            ? new RecordAnswer(['uid' => $record->uid], 'Session deleted.')
            : new RecordAnswer($this->schedule->openedSession($this->event, EventAgendaSession::query()->where('uid', $record->uid)->firstOrFail()), 'Session saved.');
    }
}
