<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Str;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\Uid;

/**
 * What a ticket is found by at an event, in check-in and at the food counter: its QR (the
 * registration's uid), or its short code typed in where scanning doesn't work: 6 letters and
 * digits, e.g. K7M4QX, shown under the QR as "K7M 4QX". It counts only at its own event.
 */
final class TicketCode
{
    /** Nothing that is easily mixed up (0 and O; 1, I and L), and no vowels, so that no word comes out. */
    private const LETTERS = '23456789BCDFGHJKMNPQRSTVWXYZ';

    private const LENGTH = 6;

    public const NOT_FOUND = 'not_found';

    public const OTHER_EVENT = 'other_event';

    /** The door's place was deleted, or lost its limit, while the page was open. */
    public const STALE_PLACE = 'This door\'s place has changed or gone: reload the page and choose where you check people in.';

    /** A new code, by chance, that no other ticket of the event has. */
    public static function make(int $eventId): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            }
        } while (EventRegistration::query()->where('event_id', $eventId)->where('short_code', $code)->exists());

        return $code;
    }

    /**
     * The registration a scanned or typed code belongs to, or why there is none: NOT_FOUND | OTHER_EVENT.
     */
    public static function find(Event $event, string $code): EventRegistration|string
    {
        // Typed with a space, a hyphen or in small letters: the same.
        $short = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        if (strlen($short) === self::LENGTH) {
            return EventRegistration::query()->where('event_id', $event->id)->where('short_code', $short)->first()?->setRelation('event', $event) ?? self::NOT_FOUND;
        }

        // The QR holds the uid; a link to it (or spaces) is accepted too: its last part. A pass
        // from before the move to UUIDs (an old ULID, e.g. one saved on a phone) still works.
        $uid = Uid::normalize(trim(basename(trim($code))));
        $registration = Uid::isUuid($uid) ? EventRegistration::query()->where('uid', $uid)->first() : null;
        if (! $registration) {
            return self::NOT_FOUND;
        }

        return (int) $registration->event_id === (int) $event->id ? $registration->setRelation('event', $event) : self::OTHER_EVENT;
    }

    /** What the page says when find() has none, with the code, so that a typing mistake is seen. */
    public static function why(string $result, string $code): string
    {
        if ($result === self::OTHER_EVENT) {
            return 'This pass is for another event.';
        }
        $short = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        // Another QR can hold a long text.
        $shown = strlen($short) === self::LENGTH ? substr($short, 0, 3).' '.substr($short, 3) : Str::limit(trim($code), 40);

        return EventWords::t('No ticket with ').($shown === '' ? 'this code' : 'the code '.$shown).' at this event.';
    }

    /** Why someone whose registration isn't confirmed gets nothing yet; null: it is confirmed. */
    public static function notConfirmed(EventRegistration $registration): ?string
    {
        return match ($registration->status) {
            EventRegistration::STATUS_REGISTERED => null,
            EventRegistration::STATUS_AWAITING_PAYMENT => 'Not paid yet: '.$registration->displayName().' still has to pay.',
            EventRegistration::STATUS_UNDER_REVIEW => 'Payment still being checked for '.$registration->displayName().'.',
            default => 'This registration is cancelled.',
        };
    }
}
