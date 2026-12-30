<?php

namespace Iquesters\Event\Support;

use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationClosing;

/**
 * An organisation with an event that is published and not over yet stays active: with an
 * inactive one its admins and crew are out, and nobody could run the event. So it can't be
 * made inactive meanwhile, and no event is published while it is inactive.
 */
class OrganisationInUse
{
    /** Event titles named in the reason; the others are counted. */
    private const NAMED = 3;

    public static function register(): void
    {
        // organisation 2.10 and later.
        if (class_exists(OrganisationClosing::class)) {
            OrganisationClosing::blocker('event', fn (Organisation $organisation) => self::reasons($organisation));
        }
    }

    /** @return array<int, string> */
    public static function reasons(Organisation $organisation): array
    {
        $events = Event::query()->upcoming()->where('organisation_id', $organisation->id);
        $count = (clone $events)->count();
        if ($count === 0) {
            return [];
        }

        $names = $events->orderBy('starts_at')->orderBy('id')->limit(self::NAMED)->pluck('title')->implode(', ');
        $more = $count > self::NAMED ? ' and '.($count - self::NAMED).' more' : '';

        return $count === 1
            ? ["It has an event that is not over yet: {$names}. Cancel the event first, or wait until it is over."]
            : ["It has {$count} events that are not over yet: {$names}{$more}. Cancel them first, or wait until they are over."];
    }

    /**
     * An event about to be saved: published and not over needs an active organisation. One that
     * already was so in the same organisation can still be changed (and cancelled).
     *
     * @param  array<string, mixed>  $columns  the event's new values
     *
     * @throws ValidationException on "status"
     */
    public static function checkPublishing(array $columns, ?Event $event = null): void
    {
        $new = ($event ? clone $event : new Event)->fill($columns);
        if (! self::running($new) || ($event && self::running($event) && (int) $event->organisation_id === (int) $new->organisation_id)) {
            return;
        }

        $organisation = Organisation::query()->find($new->organisation_id);
        if ($organisation && $organisation->status !== 'active') {
            throw ValidationException::withMessages(['status' => "{$organisation->name} is inactive. Make it active first, then publish the event."]);
        }
    }

    private static function running(Event $event): bool
    {
        return $event->status === Event::STATUS_PUBLISHED && ! $event->isPast();
    }
}
