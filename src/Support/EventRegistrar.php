<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventSessionReservation;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;

/**
 * Registering and cancelling, with the capacity checked under a lock so two
 * people can't take the last seat at once.
 */
class EventRegistrar
{
    public function __construct(private EventSeating $seating, private EventSchedule $schedule) {}

    /**
     * @param  mixed  $days  Schedule: the days they come (day uids), when the event asks
     *
     * @throws \DomainException with a message for the person
     * @throws ValidationException a day is full, or none chosen
     */
    public function register(Authenticatable $user, Event $event, int $guests = 0, ?string $note = null, mixed $days = null, mixed $seats = null): EventRegistration
    {
        if (! EventAccess::mayRegister($user, $event)) {
            throw new \DomainException('Only members of '.$event->organisation?->name.' can register.');
        }

        if ($event->is_paid) {
            throw new \DomainException('This event has paid registration: use its registration form.');
        }

        $guests = max(0, min(EventRegistration::MAX_GUESTS, $guests));

        return DB::transaction(function () use ($user, $event, $guests, $note, $days, $seats) {
            // Lock the event row: registrations for it are counted one at a time.
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            $existing = EventRegistration::query()
                ->where('event_id', $event->id)
                ->where('user_id', $user->getAuthIdentifier())
                ->first();
            if ($existing?->isActive()) {
                throw new \DomainException("You're already registered.");
            }

            if ($reason = $event->registrationClosedReason()) {
                throw new \DomainException($reason);
            }
            $left = $event->seatsLeft();
            if ($left !== null && $left < 1 + $guests) {
                throw new \DomainException($left === 1 ? 'Only 1 place is left.' : "Only {$left} places are left.");
            }

            $values = ['status' => EventRegistration::STATUS_REGISTERED, 'guests' => $guests, 'note' => $note ? mb_substr(trim($note), 0, 500) : null];
            // Schedule: "Which days will you come?" (each day with room for them).
            $values['days'] = $this->schedule->chosenDays($event, $days, $event->isOnline() ? 0 : 1 + $guests, $existing);

            $registration = $existing
                ? tap($existing)->update($values)
                : EventRegistration::create($values + ['event_id' => $event->id, 'user_id' => $user->getAuthIdentifier()]);
            // Seating: the seats chosen (one for each person), else the best left, together
            // (no seats left: not registered).
            $this->seating->sync($registration->setRelation('event', $event), is_array($seats) ? $seats : null);

            return $registration;
        });
    }

    public function cancel(Authenticatable $user, Event $event): void
    {
        $registrations = EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', EventRegistration::STATUS_REGISTERED);
        $cancelled = (clone $registrations)->get();
        $ids = $cancelled->pluck('id')->all();
        EventSeating::releaseAll($ids);
        // Schedule: the seats they reserved at sessions.
        EventSessionReservation::query()->whereIn('registration_id', $ids)->delete();
        $registrations->update(['status' => EventRegistration::STATUS_CANCELLED]);
        // Their email (where the app turns it on).
        $cancelled->each(fn (EventRegistration $registration) => EventNotifications::cancelled($registration->setRelation('event', $event)));
    }

    /** Their registration holding places (confirmed, or a paid one waiting for payment). */
    public function registrationOf(Authenticatable $user, Event $event): ?EventRegistration
    {
        return EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->with('order')
            ->first();
    }
}
