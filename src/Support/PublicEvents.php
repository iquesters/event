<?php

namespace Iquesters\Event\Support;

use Iquesters\Foundation\Support\PublicSite;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\LocalTime;

/**
 * The events anyone may find: the public list (/explore/events, the apps' Events tab) and
 * its API (/api/event/v1/public/events). One place for who sees what, used by the website
 * and the apps alike:
 *   - public: listed for everyone, signed in or not;
 *   - members: listed only for members of that event's organisation (no one else sees it at all);
 *   - drafts: never. Cancelled ones stay listed (marked), so a shared link doesn't vanish.
 */
class PublicEvents
{
    public const PER_PAGE = 12;

    /** upcoming: not over yet; week: upcoming and starting in the next 7 days; past: over. */
    public const WHEN = ['upcoming', 'week', 'past'];

    /** in_person: can come in person (in person, or both); online: can join online (online, or both). */
    public const MODES = ['in_person', 'online'];

    public const PRICES = ['free', 'paid'];

    /**
     * The events this viewer may find, with the filters applied.
     *
     * mine: only the events of the viewer's own organisations (nothing when signed out).
     *
     * @param  array{q?: ?string, when?: ?string, mode?: ?string, price?: ?string, organisation?: ?string, mine?: mixed}  $filters
     */
    public static function query(?Authenticatable $viewer, array $filters = []): Builder
    {
        $past = ($filters['when'] ?? null) === 'past';
        $search = trim((string) ($filters['q'] ?? ''));

        return self::visibleTo($viewer)
            // Upcoming: not over yet, soonest first. Past: most recent first.
            ->when($past,
                fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('ends_at', '<', now())
                    ->orWhere(fn (Builder $q) => $q->whereNull('ends_at')->where('starts_at', '<', now()->startOfDay())))
                    ->orderByDesc('starts_at'),
                fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('ends_at', '>=', now())
                    ->orWhere(fn (Builder $q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->startOfDay())))
                    ->orderBy('starts_at'))
            ->when(($filters['when'] ?? null) === 'week', fn (Builder $q) => $q->where('starts_at', '<', now()->addDays(7)))
            ->when(! empty($filters['mine']), fn (Builder $q) => $q->whereIn('organisation_id', self::memberOrganisationIds($viewer) ?: [0]))
            ->when(($filters['mode'] ?? null) === 'in_person', fn (Builder $q) => $q->whereIn('location_type', [Event::LOCATION_IN_PERSON, Event::LOCATION_HYBRID]))
            ->when(($filters['mode'] ?? null) === 'online', fn (Builder $q) => $q->whereIn('location_type', [Event::LOCATION_ONLINE, Event::LOCATION_HYBRID]))
            ->when(($filters['price'] ?? null) === 'free', fn (Builder $q) => $q->where('is_paid', false))
            ->when(($filters['price'] ?? null) === 'paid', fn (Builder $q) => $q->where('is_paid', true))
            ->when(! empty($filters['organisation']), fn (Builder $q) => $q->whereHas('organisation', fn (Builder $q) => $q->where('uid', $filters['organisation'])))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('title', 'like', '%'.self::escapeLike($search).'%')
                ->orWhere('venue', 'like', '%'.self::escapeLike($search).'%')
                ->orWhere('address', 'like', '%'.self::escapeLike($search).'%')
                ->orWhereHas('organisation', fn (Builder $q) => $q->where('name', 'like', '%'.self::escapeLike($search).'%'))))
            ->orderBy('id');
    }

    /** A page of cards, for the list page and the API. */
    public static function page(?Authenticatable $viewer, array $filters, int $page = 1, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $events = self::query($viewer, $filters)->paginate(min(max($perPage, 1), 50), ['*'], 'page', max($page, 1));
        $registered = self::registrationStatuses($viewer, $events->getCollection()->pluck('id')->all());
        $events->setCollection($events->getCollection()->map(fn (Event $event) => self::card($event, $registered)));

        return $events;
    }

    /** One event this viewer may see (by uid), or null. */
    public static function find(?Authenticatable $viewer, string $uid): ?Event
    {
        return self::visibleTo($viewer)->where('uid', $uid)->first();
    }

    /** Published or cancelled events this viewer may see, past or upcoming. */
    public static function visibleTo(?Authenticatable $viewer): Builder
    {
        $memberOf = self::memberOrganisationIds($viewer);

        return Event::query()
            ->with('organisation:id,uid,name')
            ->whereIn('status', [Event::STATUS_PUBLISHED, Event::STATUS_CANCELLED])
            ->where(fn (Builder $q) => $q->where('visibility', Event::VISIBILITY_PUBLIC)
                ->when($memberOf !== [], fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q
                    ->where('visibility', Event::VISIBILITY_MEMBERS)
                    ->whereIn('organisation_id', $memberOf))));
    }

    /**
     * An event as a card: what a list shows. Times are UTC (ISO 8601); each viewer's page or
     * app shows them in their own zone and format.
     *
     * @param  array<int, int>|array<int, string>  $registeredIds  the viewer's events (registered, or
     *         waiting to pay): a list of event ids, or event id => registration status
     * @return array<string, mixed>
     */
    public static function card(Event $event, array $registeredIds = []): array
    {
        $statuses = array_is_list($registeredIds)
            ? array_fill_keys(array_map('intval', $registeredIds), EventRegistration::STATUS_REGISTERED)
            : $registeredIds;
        $myStatus = $statuses[(int) $event->id] ?? null;

        [, $from, $to] = $event->themeColors();
        $organisation = $event->organisation;
        $closed = $event->registrationClosedReason();

        return [
            'uid' => $event->uid,
            'title' => $event->title,
            'starts_at' => $event->starts_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'ends_at' => $event->ends_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            // For pages: the start in this viewer's zone and format (apps format starts_at themselves).
            'when_label' => $event->localStart()->format(LocalTime::style('daytime')),
            'month_label' => $event->localStart()->format('M'),
            'day_label' => $event->localStart()->format('j'),
            'location_type' => $event->location_type,
            // Where: the venue for in person (and both); online events have no place.
            'place' => $event->isOnline() ? null : ($event->venue ?: null),
            'address' => $event->isOnline() ? null : ($event->address ?: null),
            'cover_url' => $event->coverUrl() ? url($event->coverUrl()) : null,
            'colors' => ['from' => $from, 'to' => $to],
            'visibility' => $event->visibility,
            'status' => $event->status,
            'cancelled' => $event->status === Event::STATUS_CANCELLED,
            'past' => $event->isPast(),
            'is_paid' => (bool) $event->is_paid,
            'price_from' => $priceFrom = ($event->is_paid ? self::priceFrom($event) : null),
            // Ready-made words for a card: "Free", "₹600", "From ₹500", "Paid"; "Online", "Town Hall · and online".
            'price_label' => self::priceLabel($event, $priceFrom),
            'where_label' => match (true) {
                $event->isOnline() => 'Online',
                $event->isHybrid() => ($event->venue ? $event->venue.' · ' : '').'and online',
                default => $event->venue ?: ($event->address ?: 'In person'),
            },
            'registration_open' => $closed === null,
            'registration_closed_reason' => $closed,
            // Any active registration (confirmed, waiting to pay, payment being checked).
            'registered' => $myStatus !== null,
            // Which one: registered (confirmed) | awaiting_payment | payment_under_review | null.
            // "You're going" only for a confirmed one; "Pay now" while it waits to pay.
            'registration_status' => $myStatus,
            'to_pay' => $myStatus === EventRegistration::STATUS_AWAITING_PAYMENT,
            'organisation' => $organisation ? [
                'uid' => $organisation->uid,
                'name' => $organisation->name,
                'logo_url' => self::logoUrl($organisation),
            ] : null,
            // The web page: public events have their own page; members-only ones the members' page.
            'url' => $event->visibility === Event::VISIBILITY_PUBLIC
                ? PublicSite::route('events.public', $event->uid)
                : PublicSite::route('events.show', $event->uid),
        ];
    }

    /**
     * The cheapest paid ticket on sale, or null (sold out, or none on sale yet). Free tickets
     * (e.g. children) don't count: a ₹600 event with a free child ticket isn't "from ₹0".
     */
    public static function priceFrom(Event $event): ?float
    {
        $prices = self::paidPrices($event);

        return $prices === [] ? null : min($prices);
    }

    /** "₹600" when there is one price, "From ₹500" when there are several. */
    private static function priceLabel(Event $event, ?float $priceFrom): string
    {
        if (! $event->is_paid) {
            return 'Free';
        }
        if ($priceFrom === null) {
            return 'Paid';
        }
        $amount = '₹'.rtrim(rtrim(number_format($priceFrom, 2), '0'), '.');

        return count(array_unique(self::paidPrices($event))) > 1 ? 'From '.$amount : $amount;
    }

    /** @return array<int, float> the prices above zero of the tickets on sale */
    private static function paidPrices(Event $event): array
    {
        try {
            $prices = array_map('floatval', array_column(EventPaidRegistrar::prices($event), 'price'));
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_filter($prices, fn (float $p) => $p > 0));
    }

    /** @return array<int, string> event id => the viewer's active registration's status */
    public static function registrationStatuses(?Authenticatable $viewer, array $eventIds): array
    {
        if (! $viewer || $eventIds === []) {
            return [];
        }

        return EventRegistration::query()
            ->where('user_id', $viewer->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->whereIn('event_id', $eventIds)
            ->pluck('status', 'event_id')->mapWithKeys(fn ($status, $id) => [(int) $id => (string) $status])->all();
    }

    /** @return array<int, int> */
    public static function registeredEventIds(?Authenticatable $viewer, array $eventIds): array
    {
        if (! $viewer || $eventIds === []) {
            return [];
        }

        return EventRegistration::query()
            ->where('user_id', $viewer->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->whereIn('event_id', $eventIds)
            ->pluck('event_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, int> */
    private static function memberOrganisationIds(?Authenticatable $viewer): array
    {
        $access = 'Iquesters\Organisation\Support\OrganisationAccess';

        return $viewer && class_exists($access) ? $access::memberOrganisationIds($viewer) : [];
    }

    private static function logoUrl(object $organisation): ?string
    {
        $profile = 'Iquesters\Organisation\Support\OrganisationProfile';

        return class_exists($profile) && $organisation->getMetaValue($profile::LOGO) && Route::has('organisations.logo')
            ? route('organisations.logo', $organisation->uid) : null;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
