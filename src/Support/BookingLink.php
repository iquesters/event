<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Organisation\Support\OrganisationAccess;

/**
 * An event people book on the organiser's own website: the event page's button opens that
 * link, and this app takes no registration or payment for it. Only a super admin decides
 * it, event by event; the organisation's admins see the link but can't change it.
 */
final class BookingLink
{
    /** The event form shows this only while people book on another website. */
    public const ELSEWHERE = ['field' => 'booking_mode', 'equals' => Event::BOOKING_EXTERNAL];

    /** …and this only while they book here. A new event has nothing saved: here. */
    public const HERE = ['field' => 'booking_mode', 'equals' => [Event::BOOKING_OWN, '']];

    /** How long the button's address says whose it is; later the click counts as a guest's. */
    private const KNOWS_WHO_MINUTES = 120;

    public static function mayChoose(?Authenticatable $user): bool
    {
        return OrganisationAccess::isPlatformAdmin($user);
    }

    // ---- The event form ----

    /** In the Basics step: it decides what the other steps ask. */
    public static function fields(): array
    {
        // A super admin's only; a new event has nothing saved yet.
        $show = [self::ELSEWHERE, ['field' => 'may_change_booking', 'equals' => [true, '']]];

        return [
            ['id' => 'booking_mode', 'label' => 'How people book', 'type' => 'radio', 'inline' => false, 'default' => Event::BOOKING_OWN, 'optionsFrom' => ['url' => '/events/manage/options/booking', 'hideWhenEmpty' => true]],
            ['id' => 'booking_url', 'showWhen' => $show, 'label' => 'Booking link', 'type' => 'url', 'required' => true, 'size' => 12, 'maxLength' => 500, 'placeholder' => 'https://', 'helperText' => 'The full address, starting with https://. A WhatsApp link (https://wa.me/…) works too.'],
            ['id' => 'booking_label', 'showWhen' => $show, 'label' => 'Button text', 'type' => 'text', 'maxLength' => 30, 'placeholder' => 'Get tickets'],
            ['id' => 'booking_price_text', 'showWhen' => $show, 'label' => 'Price text', 'type' => 'text', 'maxLength' => 40, 'placeholder' => 'e.g. From ₹2,000', 'helperText' => 'Shown as you type it.'],
        ];
    }

    /** On the Review step: the link, with a button to try it. */
    public static function previewField(): array
    {
        return ['id' => 'booking_preview', 'showWhen' => self::ELSEWHERE, 'label' => 'Booking link', 'type' => 'preview', 'size' => 12, 'url' => '/events/manage/booking/preview?event={uid}'];
    }

    /** @return list<array{value: string, label: string}> what this person may choose: nothing, unless a super admin */
    public static function options(?Authenticatable $user): array
    {
        return self::mayChoose($user) ? [
            ['value' => Event::BOOKING_OWN, 'label' => 'On '.config('app.name')],
            ['value' => Event::BOOKING_EXTERNAL, 'label' => 'On another website'],
        ] : [];
    }

    public static function row(Event $event, ?Authenticatable $user): array
    {
        return [
            'booking_mode' => $event->booking_mode ?: Event::BOOKING_OWN,
            'booking_url' => $event->booking_url,
            'booking_label' => $event->booking_label,
            'booking_price_text' => $event->booking_price_text,
            'may_change_booking' => self::mayChoose($user),
        ];
    }

    /** How the event is booked once this form is saved: as chosen by a super admin, else as it is. */
    public static function modeAfter(Request $request, ?Event $event): string
    {
        $chosen = self::mayChoose($request->user()) ? (string) $request->input('booking_mode') : '';

        return $chosen !== '' ? $chosen : ($event?->booking_mode ?: Event::BOOKING_OWN);
    }

    public static function rules(Request $request, ?Event $event): array
    {
        if (! self::mayChoose($request->user())) {
            return [];
        }
        $elsewhere = ($request->filled('booking_mode') || $request->has('booking_url')) && self::modeAfter($request, $event) === Event::BOOKING_EXTERNAL;

        return [
            'booking_mode' => ['nullable', Rule::in([Event::BOOKING_OWN, Event::BOOKING_EXTERNAL])],
            ...($elsewhere ? [
                'booking_url' => ['required', 'string', 'max:500', 'url:https'],
                'booking_label' => ['nullable', 'string', 'max:30'],
                'booking_price_text' => ['nullable', 'string', 'max:40'],
            ] : []),
        ];
    }

    public static function messages(): array
    {
        return [
            'booking_url.required' => 'Enter the link people book on.',
            'booking_url.url' => 'Enter the full link, starting with https://.',
            'booking_url.max' => 'The link is too long: at most 500 characters.',
        ];
    }

    /**
     * The event's columns to save from the form; [] when this person doesn't decide it or the
     * form didn't ask. Only the link sent (the choice didn't load): booked as it is. Booked
     * here: the link and its words go.
     */
    public static function columns(array $data, ?Authenticatable $user, ?Event $event): array
    {
        $mode = ($data['booking_mode'] ?? null) ?: (array_key_exists('booking_url', $data) ? $event?->booking_mode : null);
        if (! self::mayChoose($user) || ! $mode) {
            return [];
        }
        $elsewhere = $mode === Event::BOOKING_EXTERNAL;
        $text = fn (string $key): ?string => $elsewhere ? (trim((string) ($data[$key] ?? '')) ?: null) : null;

        return ['booking_mode' => $mode, 'booking_url' => $text('booking_url'), 'booking_label' => $text('booking_label'), 'booking_price_text' => $text('booking_price_text')];
    }

    /** @throws ValidationException people have registered here already: they keep their passes, so the event stays here */
    public static function refuseWithRegistrations(Event $event): void
    {
        if ($event->registrations()->whereIn('status', EventRegistration::ACTIVE_STATUSES)->exists()) {
            throw ValidationException::withMessages(['booking_mode' => 'People have already registered on '.config('app.name').', so booking can\'t move to another website.']);
        }
    }

    // ---- The event page, the cards and the API ----

    /** The booking button's words: the event's own, else the usual ones. */
    public static function label(Event $event): string
    {
        return $event->booking_label ?: EventWords::t('Get tickets');
    }

    /**
     * How an event is booked, for its card and page. The link only while people can book.
     *
     * @return array{mode: string, open: bool, url: ?string, label: ?string, price_text: ?string, host: ?string, closed_reason: ?string}
     */
    public static function payload(Event $event): array
    {
        if (! $event->isBookedElsewhere()) {
            return ['mode' => Event::BOOKING_OWN, 'open' => false, 'url' => null, 'label' => null, 'price_text' => null, 'host' => null, 'closed_reason' => null];
        }
        $closed = $event->bookingClosedReason();

        return [
            'mode' => Event::BOOKING_EXTERNAL,
            'open' => $closed === null,
            'url' => $closed === null ? $event->booking_url : null,
            'label' => self::label($event),
            'price_text' => $event->booking_price_text,
            'host' => $event->bookingHost(),
            'closed_reason' => $closed,
        ];
    }

    /**
     * What the button opens: our own address, which counts the click and sends them on; for the
     * event's own admins the link itself, as their clicks aren't counted. Add from=app (or card,
     * organisation) to say where it was clicked.
     */
    public static function openUrl(Event $event, ?Authenticatable $viewer): ?string
    {
        if (! $event->isBookedElsewhere() || $event->bookingClosedReason() !== null) {
            return null;
        }
        if ($viewer && EventAccess::canManageEvent($viewer, $event)) {
            return $event->booking_url;
        }

        // Signed in: whose button it is, signed; only for a while, in case the address is passed on.
        // Members only: always signed, so only someone who was shown the event can use the address.
        $who = $viewer?->uid ? ['by' => $viewer->uid, 'until' => now()->addMinutes(self::KNOWS_WHO_MINUTES)->getTimestamp()] : [];

        return url($event->isPublic() && ! $who
            ? route('events.book', $event->uid, false)
            : URL::signedRoute('events.book', [$event->uid, ...$who], null, false));
    }

    /** Whose button it was: signed in here, else as openUrl() says (the website and the app have their own sign-in). */
    public static function clickedBy(Request $request, bool $signed): ?int
    {
        if ($user = $request->user()) {
            return (int) $user->getAuthIdentifier();
        }
        if (! $signed || ! $request->filled('by') || (int) $request->query('until') < now()->getTimestamp()) {
            return null;
        }

        return UserModel::query()->where('uid', (string) $request->query('by'))->value('id');
    }

    /** Where someone sees the event itself. */
    public static function pageUrl(Event $event): string
    {
        return PublicSite::route($event->isPublic() ? 'events.public' : 'events.show', $event->uid);
    }
}
