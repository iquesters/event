<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * What the rules of the page Days and sessions share. Each of its forms saves through foundation:
 * a day (AgendaDayRules), a room (AgendaRoomRules) and a new session (AgendaSessionAddRules)
 * through the entity API, a session (AgendaSessionRules) through the business entity
 * event-agenda-session. Its own setting is in AgendaLinkRules.
 */
abstract class AgendaPageRules implements RecordRules
{
    use Loggable;

    protected ?Event $event = null;

    /** @var array<string, array{0: mixed, 1: mixed}> field => [old, new] */
    private array $changes = [];

    /** @var list<string> other fields that change, without their values */
    private array $others = [];

    public function __construct(protected readonly EventSchedule $schedule) {}

    /** The event a new room or session is for: "?event={uid}" in the address. */
    protected function named(array $input): ?Event
    {
        return is_string($input['event'] ?? null) ? Event::query()->where('uid', $input['event'])->first() : null;
    }

    /** An event they manage, with Agenda on; anything else looks missing. */
    protected function manages(?Authenticatable $user, ?Event $event): bool
    {
        $this->event = $event;

        return $event && EventAccess::canManageEvent($user, $event) && $this->schedule->isOn($event);
    }

    /**
     * Remember what these values change, for the activity log.
     *
     * @param  list<string>  $shown  fields that may be there with their values: nothing about a person
     */
    protected function compare(Model $record, array $values, array $shown): void
    {
        $new = (clone $record)->fill($values);
        $changed = array_keys($new->getDirty());
        foreach (array_intersect($shown, $changed) as $field) {
            $this->changes[$field] = [$record->getAttribute($field), $new->getAttribute($field)];
        }
        $this->others = array_values(array_diff($changed, $shown));
    }

    /** One entry with what compare() found and these details; nothing changed: none. */
    protected function sayChanged(RecordHistory $history, string $action, object $record, string $table, array $details = []): void
    {
        $changes = EventActivity::changes($this->changes, $this->others);
        if ($changes !== []) {
            $this->say($history, $action, $record, $table, $changes + $details);
        }
    }

    protected function say(RecordHistory $history, string $action, object $record, string $table, array $details = []): void
    {
        $history->say('event.'.$action, [$table, (string) $record->uid], $details, (int) $this->event->organisation_id);
    }
}
