<?php

namespace Iquesters\Event\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\PublicSite;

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

    /**
     * upcoming: not over yet. today / tomorrow / weekend (the coming Saturday and Sunday) /
     * month (the rest of this calendar month): on during that time, in the viewer's own time
     * zone. week: starting in the next 7 days. past: over.
     */
    public const WHEN = ['upcoming', 'today', 'tomorrow', 'weekend', 'week', 'month', 'past'];

    /** in_person: can come in person (in person, or both); online: can join online (online, or both). */
    public const MODES = ['in_person', 'online'];

    public const PRICES = ['free', 'paid'];

    /** soonest: starting first (past: the most recent first); popular: most going; newest: added last. */
    public const SORTS = ['soonest', 'popular', 'newest'];

    /** The words the filter sheet shows for each "when". */
    public const WHEN_LABELS = [
        'upcoming' => 'Any upcoming', 'today' => 'Today', 'tomorrow' => 'Tomorrow', 'weekend' => 'This weekend',
        'week' => 'Next 7 days', 'month' => 'This month', 'past' => 'Past',
    ];

    /**
     * The events this viewer may find, with the filters applied, in the chosen order.
     *
     * Filters (all optional): q (words in the title, place or organiser); when (WHEN) or a
     * from / to date (Y-m-d) in the viewer's zone (tz, else theirs); mode; price; type, city,
     * organisation (one, or several as a list or "a,b"); available (only events one can still
     * register for); mine (only the viewer's own organisations' events; nothing when signed out).
     * sort: SORTS.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function query(?Authenticatable $viewer, array $filters = []): Builder
    {
        $past = ($filters['when'] ?? null) === 'past';
        $query = self::filtered($viewer, $filters);
        // Test organisations' events after the others, in every order (organisation 2.9 and later).
        $organisations = 'Iquesters\Organisation\Support\PublicOrganisations';
        if (method_exists($organisations, 'testLast')) {
            $organisations::testLast($query, 'events.organisation_id');
        }

        return match ($filters['sort'] ?? 'soonest') {
            'popular' => $query->select('events.*')->selectSub(self::goingSql(), 'going_count')
                ->orderByDesc('going_count')->orderBy('starts_at')->orderBy('id'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            // Upcoming: soonest first. Past: most recent first.
            default => $past ? $query->orderByDesc('starts_at')->orderBy('id') : $query->orderBy('starts_at')->orderBy('id'),
        };
    }

    /**
     * The visible events with the filters applied (no order). $except leaves one filter out:
     * the filter sheet's counts for a section are with every other filter applied.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function filtered(?Authenticatable $viewer, array $filters = [], ?string $except = null): Builder
    {
        $f = fn (string $key) => $key === $except ? null : ($filters[$key] ?? null);
        $search = trim((string) $f('q'));
        $types = self::list($f('type'));
        $cities = self::list($f('city'));
        $organisations = self::list($f('organisation'));
        $query = self::visibleTo($viewer);
        self::applyWhen($query, $except === 'when' ? [] : $filters);

        return $query
            ->when(! empty($f('mine')), fn (Builder $q) => $q->whereIn('organisation_id', self::memberOrganisationIds($viewer) ?: [0]))
            ->when($f('mode') === 'in_person', fn (Builder $q) => $q->whereIn('location_type', [Event::LOCATION_IN_PERSON, Event::LOCATION_HYBRID]))
            ->when($f('mode') === 'online', fn (Builder $q) => $q->whereIn('location_type', [Event::LOCATION_ONLINE, Event::LOCATION_HYBRID]))
            // Booked on another website: only that website knows the price, so neither.
            ->when($f('price') === 'free', fn (Builder $q) => $q->where('is_paid', false)->where('booking_mode', Event::BOOKING_OWN))
            ->when($f('price') === 'paid', fn (Builder $q) => $q->where('is_paid', true)->where('booking_mode', Event::BOOKING_OWN))
            ->when($types !== [], fn (Builder $q) => $q->whereIn('type', $types))
            ->when($cities !== [], fn (Builder $q) => $q->whereIn('city', $cities))
            ->when($organisations !== [], fn (Builder $q) => $q->whereHas('organisation', fn (Builder $q) => $q->whereIn('uid', $organisations)))
            ->when(! empty($f('available')), fn (Builder $q) => self::whereOpen($q))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('title', 'like', '%'.self::escapeLike($search).'%')
                ->orWhere('venue', 'like', '%'.self::escapeLike($search).'%')
                ->orWhere('address', 'like', '%'.self::escapeLike($search).'%')
                ->orWhere('city', 'like', '%'.self::escapeLike($search).'%')
                ->orWhereHas('organisation', fn (Builder $q) => $q->where('name', 'like', '%'.self::escapeLike($search).'%'))));
    }

    /**
     * The filter sheet: each section's options with how many events each would show (with
     * every other filter applied), and the total with all of them.
     *
     * @param  array<string, mixed>  $filters
     * @return array{total: int, sections: array<int, array{key: string, label: string, multiple: bool, options: array<int, array{value: string, label: string, count: int}>}>}
     */
    public static function facets(?Authenticatable $viewer, array $filters = []): array
    {
        // Counted per value of a column, with every filter but its own ($key).
        $grouped = function (string $column, string $key) use ($viewer, $filters) {
            return self::filtered($viewer, $filters, $key)->toBase()
                ->whereNotNull($column)->where($column, '!=', '')
                ->select($column)->selectRaw('COUNT(*) AS n')->groupBy($column)->orderBy($column)
                ->pluck('n', $column)->all();
        };
        $option = fn (string $value, string $label, int $n) => ['value' => $value, 'label' => $label, 'count' => $n];

        // When: past is its own list, so not offered as a choice among upcoming times.
        $when = [];
        foreach (array_diff(self::WHEN, ['upcoming', 'past']) as $value) {
            $when[] = $option($value, self::WHEN_LABELS[$value], self::filtered($viewer, array_merge($filters, ['when' => $value, 'from' => null, 'to' => null]))->count());
        }
        $price = [];
        foreach (self::PRICES as $value) {
            $price[] = $option($value, $value === 'free' ? 'Free' : 'Paid', self::filtered($viewer, array_merge($filters, ['price' => $value]))->count());
        }
        $mode = [];
        foreach (self::MODES as $value) {
            $mode[] = $option($value, $value === 'in_person' ? 'In person' : 'Online', self::filtered($viewer, array_merge($filters, ['mode' => $value]))->count());
        }
        $types = [];
        foreach ($grouped('type', 'type') as $type => $n) {
            $types[] = $option((string) $type, (string) $type, (int) $n);
        }
        $cities = [];
        foreach ($grouped('city', 'city') as $city => $n) {
            $cities[] = $option((string) $city, (string) $city, (int) $n);
        }
        // By organiser: counted per organisation, then named (sorted by name).
        $byOrganisation = $grouped('organisation_id', 'organisation');
        $organisations = [];
        if ($byOrganisation !== []) {
            $model = (new Event)->organisation()->getRelated();
            foreach ($model->newQuery()->whereIn('id', array_keys($byOrganisation))->orderBy('name')->get(['id', 'uid', 'name']) as $org) {
                $organisations[] = $option((string) $org->uid, (string) $org->name, (int) $byOrganisation[$org->id]);
            }
        }

        $sections = array_values(array_filter([
            ['key' => 'when', 'label' => 'When', 'multiple' => false, 'options' => $when],
            ['key' => 'price', 'label' => 'Price', 'multiple' => false, 'options' => $price],
            ['key' => 'mode', 'label' => 'How', 'multiple' => false, 'options' => $mode],
            ['key' => 'type', 'label' => 'Type', 'multiple' => true, 'options' => $types],
            ['key' => 'city', 'label' => 'City', 'multiple' => true, 'options' => $cities],
            ['key' => 'organisation', 'label' => 'Organiser', 'multiple' => true, 'options' => $organisations],
            ['key' => 'available', 'label' => 'Availability', 'multiple' => false, 'options' => [
                $option('1', 'Can still register', self::filtered($viewer, array_merge($filters, ['available' => true]))->count()),
            ]],
        ], fn (array $section) => $section['options'] !== []));

        return ['total' => self::filtered($viewer, $filters)->count(), 'sections' => $sections];
    }

    /** "when" (or a from / to date) as a time window, in the viewer's zone. */
    private static function applyWhen(Builder $query, array $filters): void
    {
        $when = $filters['when'] ?? null;
        $zone = self::zone($filters['tz'] ?? null);
        $now = now();
        $over = fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('ends_at', '<', $now)
            ->orWhere(fn (Builder $q) => $q->whereNull('ends_at')->where('starts_at', '<', $now->copy()->setTimezone($zone)->startOfDay()->utc())));

        if ($when === 'past') {
            $over($query);

            return;
        }
        // Not over yet (an event without an end counts until the end of its day).
        $query->where(fn (Builder $q) => $q->where('ends_at', '>=', $now)
            ->orWhere(fn (Builder $q) => $q->whereNull('ends_at')->where('starts_at', '>=', $now->copy()->setTimezone($zone)->startOfDay()->utc())));

        $local = $now->copy()->setTimezone($zone);
        [$from, $to] = match ($when) {
            'today' => [$local->copy()->startOfDay(), $local->copy()->endOfDay()],
            'tomorrow' => [$local->copy()->addDay()->startOfDay(), $local->copy()->addDay()->endOfDay()],
            // The coming weekend; on a Saturday or Sunday, this one.
            'weekend' => match (true) {
                $local->isSaturday() => [$local->copy()->startOfDay(), $local->copy()->addDay()->endOfDay()],
                $local->isSunday() => [$local->copy()->startOfDay(), $local->copy()->endOfDay()],
                default => [$saturday = $local->copy()->next(CarbonInterface::SATURDAY)->startOfDay(), $saturday->copy()->addDay()->endOfDay()],
            },
            'week' => [$local->copy(), $local->copy()->addDays(7)],
            'month' => [$local->copy(), $local->copy()->endOfMonth()],
            default => [self::date($filters['from'] ?? null, $zone)?->startOfDay(), self::date($filters['to'] ?? null, $zone)?->endOfDay()],
        };
        // On during the window: starts before it ends, and ends (or starts) after it starts.
        if ($to) {
            $query->where('starts_at', '<=', $to->copy()->utc());
        }
        if ($from) {
            $query->whereRaw('COALESCE(ends_at, starts_at) >= ?', [$from->copy()->utc()]);
        }
    }

    /** Can still register: as Event::registrationClosedReason(), in the database. */
    private static function whereOpen(Builder $query): void
    {
        $now = now();
        $query->where('status', Event::STATUS_PUBLISHED)
            ->where('registration_open', true)
            ->where(fn (Builder $q) => $q->whereNull('registration_opens_at')->orWhere('registration_opens_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('registration_closes_at')->orWhere('registration_closes_at', '>', $now))
            // Not over (Event::isPast): its end, else the end of the day it starts (one today with no end stays open all day).
            ->where(fn (Builder $q) => $q->where('ends_at', '>=', $now)->orWhere(fn (Builder $q) => $q->whereNull('ends_at')->where('starts_at', '>=', $now->copy()->startOfDay())))
            // Not full; in person and online always has room online.
            ->where(fn (Builder $q) => $q->whereNull('capacity')
                ->orWhere('location_type', Event::LOCATION_HYBRID)
                ->orWhereRaw('capacity > ('.self::goingSql().')'));
    }

    /** The places taken (people, guests included) of the active registrations, as SQL. */
    private static function goingSql(): string
    {
        $table = (new EventRegistration)->getTable();
        $statuses = implode(',', array_map(fn ($s) => "'".$s."'", EventRegistration::ACTIVE_STATUSES));

        return "SELECT COALESCE(SUM(1 + {$table}.guests), 0) FROM {$table} WHERE {$table}.event_id = events.id AND {$table}.status IN ({$statuses})";
    }

    /** A filter given as one value, a list, or "a,b". @return array<int, string> */
    private static function list(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map(fn ($v) => mb_substr(trim((string) $v), 0, 100), $values), fn ($v) => $v !== '')));
    }

    /** The zone for day windows: the one given (tz), if real, else the viewer's. */
    private static function zone(?string $tz): string
    {
        return $tz && in_array($tz, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $tz : LocalTime::zone();
    }

    private static function date(?string $value, string $zone): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $value, $zone);
        } catch (\Throwable) {
            return null;
        }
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
     *                                                             waiting to pay): a list of event ids, or event id => registration status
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
            'city' => $event->isOnline() ? null : ($event->city ?: null),
            'type' => $event->type ?: null,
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
            // Booked on another website: its link and words (mode: own | external). Nobody registers
            // here then, so registration_open is false and booking.open says whether they can book there.
            'booking' => BookingLink::payload($event),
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
        if ($event->isBookedElsewhere()) {
            return $event->booking_price_text ?: 'See booking site';
        }
        if (! $event->is_paid) {
            return 'Free';
        }
        // A meal everyone must take is part of what it costs.
        $meal = EventMeals::describe($event);
        $must = $meal && $meal['required'] ? $meal['price'] : 0.0;
        if ($priceFrom === null) {
            // Tickets at ₹0, and the meal is what people pay for.
            return match (true) {
                $must > 0 => 'Meal '.EventMeals::money($must),
                $meal !== null && $meal['price'] > 0 => 'Free',
                default => 'Paid',
            };
        }
        $amount = '₹'.rtrim(rtrim(number_format($priceFrom, 2), '0'), '.');

        return (count(array_unique(self::paidPrices($event))) > 1 ? 'From '.$amount : $amount).($must > 0 ? ' + meal' : '');
    }

    /**
     * @return array<int, float> the prices above zero of the tickets on sale; none on sale (a
     *                           past event): the prices its tickets had, so its card says "₹600", not just "Paid"
     */
    private static function paidPrices(Event $event): array
    {
        try {
            $prices = array_map('floatval', array_column(EventPaidRegistrar::prices($event), 'price'));
        } catch (\Throwable $e) {
            PageWarnings::once('prices', 'An event is shown without its prices', $e, ['event' => $event->uid]);
            $prices = [];
        }
        $prices = array_values(array_filter($prices, fn (float $p) => $p > 0));
        if ($prices === []) {
            $had = array_map('floatval', array_column(EventProducts::ticketRows($event), 'price'));
            $prices = array_values(array_filter($had, fn (float $p) => $p > 0));
        }

        return $prices;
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
        if (! class_exists($profile) || ! Route::has('organisations.logo')) {
            return null;
        }
        // Versioned, so a changed logo shows at once (organisation modules that have logoUrl()).
        if (method_exists($profile, 'logoUrl')) {
            return $profile::logoUrl($organisation);
        }

        return $organisation->getMetaValue($profile::LOGO) ? route('organisations.logo', $organisation->uid) : null;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
