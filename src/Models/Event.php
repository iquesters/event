<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Iquesters\Event\Support\PageWarnings;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\HasMetas;
use Iquesters\Organisation\Models\Organisation;

/**
 * An event of an organisation.
 *
 * @property string $uid
 * @property string $title
 * @property string $slug
 * @property string $status
 * @property string $visibility
 * @property Carbon $starts_at
 * @property ?Carbon $ends_at
 * @property ?Carbon $registration_opens_at
 * @property ?Carbon $registration_closes_at
 * @property ?int $capacity
 * @property bool $registration_open
 */
class Event extends Model
{
    use HasMetas;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_CANCELLED];

    public const VISIBILITY_MEMBERS = 'members';

    public const VISIBILITY_PUBLIC = 'public';

    /** Its meta: when its reminder went out (Console\SendReminders). */
    public const META_REMINDED_AT = 'reminded_at';

    /** When an organiser last wrote to the people registered (Support\EventMessage). */
    public const META_MESSAGED_AT = 'messaged_at';

    /** How people book: here, or on the organiser's own website. */
    public const BOOKING_OWN = 'own';

    public const BOOKING_EXTERNAL = 'external';

    /** Where it happens: in person (venue, address), online (a link), or both (each registration chooses). */
    public const LOCATION_IN_PERSON = 'in_person';

    public const LOCATION_ONLINE = 'online';

    public const LOCATION_HYBRID = 'hybrid';

    public const LOCATIONS = [self::LOCATION_IN_PERSON, self::LOCATION_ONLINE, self::LOCATION_HYBRID];

    protected $table = 'events';

    protected $fillable = [
        'uid',
        'organisation_id',
        'title',
        'slug',
        'type',
        'description',
        'location_type',
        'cover_image',
        'theme',
        'maps_url',
        'starts_at',
        'ends_at',
        'venue',
        'address',
        'city',
        'online_url',
        'visibility',
        'status',
        'registration_open',
        'capacity',
        'registration_opens_at',
        'registration_closes_at',
        'booking_mode',
        'booking_url',
        'booking_label',
        'booking_price_text',
        'times_utc',
        'feedback_enabled',
        'feedback_anonymous',
        'is_paid',
        'child_age',
        'ask_donation',
        'with_membership',
        'meal_mode',
        'meal_price',
        'meal_required',
        'meal_product_id',
        'feature_schedule',
        'feature_venue',
        'feature_sponsors',
        'feature_on_site',
        'feature_screens',
        'feature_engagement',
        'feature_online',
        'feature_merchandise',
        'feature_stay',
        'ask_days',
        'venue_id',
        'venue_arrangement',
        'created_by',
        'updated_by',
    ];

    /** New events: times stored in UTC (see the times_utc migration). */
    protected $attributes = ['times_utc' => true];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'registration_opens_at' => 'datetime',
        'registration_closes_at' => 'datetime',
        'times_utc' => 'boolean',
        'registration_open' => 'boolean',
        'feedback_enabled' => 'boolean',
        'feedback_anonymous' => 'boolean',
        'capacity' => 'integer',
        'is_paid' => 'boolean',
        'child_age' => 'integer',
        'ask_donation' => 'boolean',
        'with_membership' => 'boolean',
        'meal_price' => 'float',
        'meal_required' => 'boolean',
        'meal_product_id' => 'integer',
        // The feature packs switched on (Support\EventFeatures), one column each.
        'feature_schedule' => 'boolean',
        'feature_venue' => 'boolean',
        'feature_sponsors' => 'boolean',
        'feature_on_site' => 'boolean',
        'feature_screens' => 'boolean',
        'feature_engagement' => 'boolean',
        'feature_online' => 'boolean',
        'feature_merchandise' => 'boolean',
        'feature_stay' => 'boolean',
        // Screens: the screen's settings (Support\EventScreens), its slides in event_screen_slides.
        'screen_wall' => 'boolean',
        'screen_approve' => 'boolean',
        'screen_rating' => 'boolean',
        'screen_qr' => 'boolean',
        'screen_seconds' => 'integer',
        // Schedule: the registration form asks "Which days will you come?".
        'ask_days' => 'boolean',
    ];

    /** The page's colour when none is chosen. */
    public const DEFAULT_COLOR = '#4f46e5';

    /** Older events kept a theme name: its colour. */
    private const THEME_NAMES = [
        'indigo' => '#4f46e5', 'rose' => '#e11d48', 'emerald' => '#059669', 'sky' => '#0284c7',
        'amber' => '#d97706', 'violet' => '#7c3aed', 'slate' => '#334155',
    ];

    /** The chosen colour (#rrggbb). */
    public function color(): string
    {
        $theme = strtolower(trim((string) $this->theme));
        if (preg_match('/^#[0-9a-f]{6}$/', $theme)) {
            return $theme;
        }

        return self::THEME_NAMES[$theme] ?? self::DEFAULT_COLOR;
    }

    /**
     * The page's two colours: the chosen one, and a deeper neighbour (hue
     * turned a little, darker) for gradients.
     *
     * @return array{0: string, 1: string, 2: string} label, from, to
     */
    public function themeColors(): array
    {
        $from = $this->color();
        [$r, $g, $b] = array_map(fn ($i) => hexdec(substr($from, $i, 2)) / 255, [1, 3, 5]);
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $d = $max - $min;
        $h = 0.0;
        $s = 0.0;
        if ($d > 0) {
            $s = $d / (1 - abs(2 * $l - 1));
            $h = match ($max) {
                $r => fmod((($g - $b) / $d), 6),
                $g => (($b - $r) / $d) + 2,
                default => (($r - $g) / $d) + 4,
            } * 60;
        }
        $to = self::hsl(fmod($h + 28 + 360, 360), $s, max(0.12, $l - 0.12));

        return [$from, $from, $to];
    }

    private static function hsl(float $h, float $s, float $l): string
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (true) {
            $h < 60 => [$c, $x, 0], $h < 120 => [$x, $c, 0], $h < 180 => [0, $c, $x],
            $h < 240 => [0, $x, $c], $h < 300 => [$x, 0, $c], default => [$c, 0, $x],
        };

        return sprintf('#%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }

    /**
     * The map to show on the public page, from the Google Maps link: its
     * coordinates or place when the link has them, else the venue and address.
     * Null without a link.
     */
    public function mapEmbedUrl(): ?string
    {
        $link = trim((string) $this->maps_url);
        if ($link === '' || $this->isOnline()) {
            return null;
        }
        // A short share link (maps.app.goo.gl/…) names nothing itself: follow it once.
        $full = self::expandMapsLink($link, $this->uid);
        $place = self::mapsPlace($full) ?? self::mapsPlace($link);
        // The link's exact place (its coordinates), else what it names, else the venue.
        $query = $place['coords'] ?? $place['name'] ?? trim($this->venue.' '.$this->address);

        return $query === '' ? null : 'https://maps.google.com/maps?q='.urlencode($query).'&z=16&output=embed';
    }

    /**
     * Where a Google Maps link points: {coords: "lat,lng"} (the place's own pin
     * !3d…!4d…, else the view's @lat,lng) and/or {name} (?q= or /place/Name).
     *
     * @return array{coords?: string, name?: string}|null
     */
    public static function mapsPlace(string $link): ?array
    {
        $place = [];
        if (preg_match('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $link, $m)
            || preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $link, $m)) {
            $place['coords'] = $m[1].','.$m[2];
        }
        parse_str((string) parse_url($link, PHP_URL_QUERY), $params);
        $name = $params['q'] ?? $params['query'] ?? null;
        if (! $name && preg_match('#/place/([^/@?]+)#', $link, $m)) {
            $name = urldecode(str_replace('+', ' ', $m[1]));
        }
        if (is_string($name) && trim($name) !== '') {
            // ?q=lat,lng is coordinates too.
            preg_match('/^\s*-?\d+\.\d+\s*,\s*-?\d+\.\d+\s*$/', $name) ? ($place['coords'] ??= preg_replace('/\s+/', '', $name)) : ($place['name'] = trim($name));
        }

        return $place === [] ? null : $place;
    }

    /** The full address behind a short Maps link (followed once, remembered); the link itself when it isn't short or can't be followed. */
    public static function expandMapsLink(string $link, ?string $eventUid = null): string
    {
        if (! preg_match('#^https?://(maps\.app\.goo\.gl|goo\.gl/maps)/#i', $link)) {
            return $link;
        }

        $key = 'event-maps-link:'.sha1($link);
        if (is_string($known = Cache::get($key))) {
            return $known;
        }
        $url = $link;
        try {
            for ($hop = 0; $hop < 4; $hop++) {
                $response = Http::timeout(5)->withoutRedirecting()->get($url);
                $next = $response->header('Location');
                if (! $response->redirect() || ! $next) {
                    break;
                }
                $url = $next;
                if (! preg_match('#^https?://(maps\.app\.goo\.gl|goo\.gl)/#i', $url)) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            PageWarnings::once('maps', 'A Google Maps link could not be followed', $e, ['event' => $eventUid]);

            return $link; // not remembered: tried again next time
        }
        // Remembered only once it leads somewhere (a link never changes where it points).
        if ($url !== $link) {
            Cache::forever($key, $url);
        }

        return $url;
    }

    /** The cover image's URL, or null (the page then draws one in the theme's colours). */
    public function coverUrl(): ?string
    {
        return $this->cover_image ? Storage::disk('public')->url($this->cover_image) : null;
    }

    /**
     * Paid-registration settings, each a column (the tickets: event_tickets, made as commerce
     * products, see EventProducts).
     */
    public const PAID_DEFAULTS = [
        // Children up to and including this age take the tickets "for children".
        'child_age' => 5,
        // Ask people registering for an optional donation (the organisation's donation product).
        'ask_donation' => false,
        // Registration is also joining the organisation: the ticket includes the membership.
        'with_membership' => false,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $event) {
            $event->uid ??= Uid::make();
            $event->slug ??= self::uniqueSlug($event->title);
        });
    }

    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($title) ?: 'event', 100, '');
        $slug = $base;
        for ($i = 2; self::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** The saved venue people choose seats at (pack Venue and seating). */
    public function seatingVenue(): BelongsTo
    {
        return $this->belongsTo(EventVenue::class, 'venue_id');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventMeta::class, 'ref_parent');
    }

    /** A paid event's tickets, in their order (EventProducts). */
    public function tickets(): HasMany
    {
        return $this->hasMany(EventTicket::class)->orderBy('sort')->orderBy('id');
    }

    /** Screens: the slides, in their order. */
    public function screenSlides(): HasMany
    {
        return $this->hasMany(EventScreenSlide::class)->orderBy('sort')->orderBy('id');
    }

    /** Schedule: its days, first first. */
    public function days(): HasMany
    {
        return $this->hasMany(EventDay::class)->orderBy('date');
    }

    /** Schedule: its rooms, in their order. */
    public function rooms(): HasMany
    {
        return $this->hasMany(EventRoom::class)->orderBy('sort')->orderBy('id');
    }

    /** Schedule: its sessions, in time order. */
    public function agendaSessions(): HasMany
    {
        return $this->hasMany(EventAgendaSession::class)->orderBy('starts_at')->orderBy('id');
    }

    /** Its feedback forms; an event can have several. */
    public function feedbackForms(): HasMany
    {
        return $this->hasMany(EventFeedbackForm::class)->orderBy('sort')->orderBy('id');
    }

    public function feedbackQuestions(): HasMany
    {
        return $this->hasMany(EventFeedbackQuestion::class)->orderBy('sort')->orderBy('id');
    }

    public function feedbackResponses(): HasMany
    {
        return $this->hasMany(EventFeedbackResponse::class);
    }

    /** Online only (no venue). */
    public function isOnline(): bool
    {
        return $this->location_type === self::LOCATION_ONLINE;
    }

    /** In one line: "Library, 5 Park Road", or "Online". */
    public function place(): string
    {
        return $this->isOnline() ? 'Online' : trim(implode(', ', array_filter([$this->venue, $this->address])));
    }

    /** In person and online: each registration says how it attends. */
    public function isHybrid(): bool
    {
        return $this->location_type === self::LOCATION_HYBRID;
    }

    /** How people attend: the registration's choice on a hybrid event, else the event's own way. */
    public function attendModeFor(?string $chosen): string
    {
        if ($this->isHybrid()) {
            return $chosen === EventRegistration::ATTEND_ONLINE ? EventRegistration::ATTEND_ONLINE : EventRegistration::ATTEND_IN_PERSON;
        }

        return $this->isOnline() ? EventRegistration::ATTEND_ONLINE : EventRegistration::ATTEND_IN_PERSON;
    }

    /**
     * Its times for showing, in the viewer's own time zone. Stored in UTC
     * (times_utc); an event made before that and not yet converted
     * (event:times-to-utc) still has them as typed, read in the app's display zone.
     */
    public function localStart(): \Carbon\Carbon
    {
        return $this->localTime($this->starts_at) ?? $this->starts_at;
    }

    public function localEnd(): ?\Carbon\Carbon
    {
        return $this->localTime($this->ends_at);
    }

    public function localOpen(): ?\Carbon\Carbon
    {
        return $this->localTime($this->registration_opens_at);
    }

    public function localClose(): ?\Carbon\Carbon
    {
        return $this->localTime($this->registration_closes_at);
    }

    /** One of its times as a form's value, in the viewer's own time zone ("2027-01-03T18:00"). */
    public function inputTime(string $attribute): ?string
    {
        return $this->localTime($this->{$attribute})?->format('Y-m-d\TH:i');
    }

    private function localTime(?\DateTimeInterface $time): ?\Carbon\Carbon
    {
        return $this->times_utc === false
            ? LocalTime::wall($time)
            : LocalTime::at($time);
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->isPast();
    }

    /** Published, not yet over. */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED)
            ->where(fn ($q) => $q->where('ends_at', '>=', now())->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->startOfDay())));
    }

    public function isPast(): bool
    {
        return $this->overAt()->isPast();
    }

    /** When it is over (UTC): its end, else the end of the day it starts. */
    public function overAt(): \Carbon\Carbon
    {
        return $this->ends_at ?? $this->starts_at->copy()->endOfDay();
    }

    public function isPublic(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLIC && $this->status !== self::STATUS_DRAFT;
    }

    /**
     * People coming: registrations (confirmed or waiting for payment) plus their
     * guests. In person and online: only those coming in person (the places are the venue's).
     */
    public function seatsTaken(): int
    {
        return (int) $this->registrations()
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            // In person and online: only the people coming in person (registered before each chose: the registrant's way).
            ->sum(DB::raw($this->isHybrid()
                ? "CASE WHEN attend_mode = '".EventRegistration::ATTEND_ONLINE."' AND online_people = 0 THEN 0 ELSE GREATEST(0, CAST(guests AS SIGNED) + 1 - CAST(online_people AS SIGNED)) END"
                : '1 + guests'));
    }

    /** A paid-registration setting (child_age, ask_donation, with_membership), with its default. */
    public function paid(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, self::PAID_DEFAULTS) ? ($this->getAttribute($key) ?? self::PAID_DEFAULTS[$key]) : $default;
    }

    public function seatsLeft(): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->seatsTaken());
    }

    /** Its first day to register is still to come. */
    public function opensLater(): bool
    {
        return $this->registration_opens_at !== null && $this->registration_opens_at->isFuture();
    }

    /** People book on the organiser's own website: nobody registers here (Support\BookingLink). */
    public function isBookedElsewhere(): bool
    {
        return $this->booking_mode === self::BOOKING_EXTERNAL;
    }

    /** That website's name: "example.com"; null when people book here. */
    public function bookingHost(): ?string
    {
        $host = $this->isBookedElsewhere() ? parse_url((string) $this->booking_url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? (string) preg_replace('/^www\./i', '', $host) : null;
    }

    /** Why nobody can book on the other website now, or null while they can. */
    public function bookingClosedReason(): ?string
    {
        return $this->closedReason();
    }

    /**
     * Why registration is closed now, or null when people can register. For someone already registered,
     * changing theirs: $ignoreFull (a full event lets them) and $ignoreOpening (so does one that opens later).
     * An event booked on another website never takes one here.
     */
    public function registrationClosedReason(bool $ignoreFull = false, bool $ignoreOpening = false): ?string
    {
        return $this->closedReason($ignoreFull, $ignoreOpening)
            ?? ($this->isBookedElsewhere() ? 'Bookings are taken on '.($this->bookingHost() ?? 'another website').'.' : null);
    }

    private function closedReason(bool $ignoreFull = false, bool $ignoreOpening = false): ?string
    {
        return match (true) {
            $this->status === self::STATUS_CANCELLED => 'This event was cancelled.',
            $this->status !== self::STATUS_PUBLISHED => 'This event is not published yet.',
            $this->isPast() => 'This event is over.',
            ! $this->registration_open => 'Registration is closed.',
            ! $ignoreOpening && $this->opensLater() => 'Registration opens on '.$this->localOpen()->format(LocalTime::style('datetime').' T').'.',
            $this->registration_closes_at !== null && $this->registration_closes_at->isPast() => 'Registration closed on '.$this->localClose()->format(LocalTime::style('date')).'.',
            // In person and online: a full venue still leaves joining online.
            ! $ignoreFull && $this->seatsLeft() === 0 && ! $this->isHybrid() => 'This event is full.',
            default => null,
        };
    }

    public function statusLabel(): string
    {
        if ($this->status === self::STATUS_PUBLISHED && $this->isPast()) {
            return 'Past';
        }

        return Str::headline($this->status);
    }
}
