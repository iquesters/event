<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\MasterList;

/**
 * The crew of an event: people its admin added, each with the duties they may do there and
 * nothing else. It counts for that one event: not a role of the site, not a membership of the
 * organisation. A page asks EventAccess::may($user, $event, EventCrew::FOOD), at every request.
 *
 * Another duty: a line in DUTIES, when an event has it in offered(), and its page asks may().
 */
final class EventCrew
{
    /** Master data; the code works with these keys. */
    public const DUTY_LIST = 'event_crew_duty';

    public const ATTENDEES = 'attendees';

    public const CHECK_IN = 'check_in';

    public const FOOD = 'food';

    public const AGENDA = 'agenda';

    public const SCREEN = 'screen';

    public const DUTIES = [
        self::ATTENDEES => 'See attendees',
        self::CHECK_IN => 'Check-in',
        self::FOOD => 'Food',
        self::AGENDA => 'Run the agenda',
        self::SCREEN => 'Screen',
    ];

    /**
     * The duties this event has: food only with food, the agenda and the screen with their packs.
     *
     * @return array<string, string> key => words
     */
    public static function offered(Event $event): array
    {
        $has = [
            self::ATTENDEES => true,
            self::CHECK_IN => true,
            self::FOOD => EventMeals::asked($event),
            self::AGENDA => EventFeatures::on($event, EventFeatures::SCHEDULE),
            self::SCREEN => EventFeatures::on($event, EventFeatures::SCREENS),
        ];

        return array_filter(MasterList::choices(self::DUTY_LIST), fn (string $duty) => $has[$duty] ?? false, ARRAY_FILTER_USE_KEY);
    }

    /** Is this person crew of the event with this duty, and is it still the crew's time? */
    public static function may(Authenticatable $user, Event $event, string $duty): bool
    {
        return ! self::isOver($event) && self::of($user, $event)
            ->whereHas('duties', fn (Builder $q) => $q
                ->where('duty', MasterList::id(self::DUTY_LIST, $duty))
                ->where('status', MasterList::id(EventCrewMember::STATUS_LIST, EventCrewMember::ACTIVE)))
            ->exists();
    }

    /** Is this person crew of the event, with any duty, also when it is over? */
    public static function has(?Authenticatable $user, Event $event): bool
    {
        return $user !== null && self::of($user, $event)->exists();
    }

    /** The crew's time is over: some hours after the event (the setting crew_access_hours_after). */
    public static function isOver(Event $event): bool
    {
        return $event->overAt()->copy()->addHours((int) ConfProvider::from(Module::EVENT)->crew_access_hours_after)->isPast();
    }

    /**
     * Where crew land after signing in, and their dashboard on the site (foundation HostAccess):
     * of the event that is on or comes first (a cancelled one last). Null: in no crew now.
     */
    public static function workPage(Authenticatable $user): ?string
    {
        $event = self::active($user)->with('event')->get()->pluck('event')
            ->reject(fn (Event $event) => self::isOver($event))->sortBy(fn (Event $event) => [$event->status === Event::STATUS_CANCELLED, $event->starts_at])->first();

        return $event ? route('events.crew.show', $event->uid) : null;
    }

    /**
     * Duties in words, in their order: "Check-in, Food".
     *
     * @param  iterable<string>  $duties
     */
    public static function inWords(iterable $duties): string
    {
        return implode(', ', array_map(
            fn (string $duty) => (string) MasterList::label(self::DUTY_LIST, $duty),
            array_values(array_intersect(array_keys(self::DUTIES), [...$duties])),
        ));
    }

    private static function of(Authenticatable $user, Event $event): Builder
    {
        return self::active($user)->where('event_id', $event->id);
    }

    /** The crews this person is in, of organisations that are on. */
    private static function active(Authenticatable $user): Builder
    {
        return EventCrewMember::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', MasterList::id(EventCrewMember::STATUS_LIST, EventCrewMember::ACTIVE))
            ->whereHas('event.organisation', fn (Builder $q) => $q->where('status', 'active'));
    }
}
