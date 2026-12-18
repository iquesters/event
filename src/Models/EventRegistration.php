<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;

/** A person's registration for an event (one per person per event). */
class EventRegistration extends Model
{
    /** Confirmed: free, or the order is paid. */
    public const STATUS_REGISTERED = 'registered';

    /** Paid registration: the order waits for payment (also after a rejected payment). */
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    /** Paid registration: proof sent, an admin checks it. */
    public const STATUS_UNDER_REVIEW = 'payment_under_review';

    public const STATUS_CANCELLED = 'cancelled';

    /** What its order's ref_type says (ref_id: the registration). */
    public const ORDER_REF = 'event_registration';

    /** Holding places. */
    public const ACTIVE_STATUSES = [self::STATUS_REGISTERED, self::STATUS_AWAITING_PAYMENT, self::STATUS_UNDER_REVIEW];

    public const LABELS = [
        self::STATUS_REGISTERED => 'Confirmed',
        self::STATUS_AWAITING_PAYMENT => 'Awaiting payment',
        self::STATUS_UNDER_REVIEW => 'Payment under review',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    public const GENDERS = ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'];

    public const MEALS = ['veg' => 'Veg', 'non_veg' => 'Non-veg'];

    /** How a registration attends an "In person and online" event. */
    public const ATTEND_IN_PERSON = 'in_person';

    public const ATTEND_ONLINE = 'online';

    public const ATTEND_MODES = [self::ATTEND_IN_PERSON => 'In person', self::ATTEND_ONLINE => 'Online'];

    /** A guest's relation to the person registering. */
    public const RELATIONS = [
        'spouse' => 'Spouse', 'child' => 'Child', 'parent' => 'Parent', 'sibling' => 'Brother / sister',
        'relative' => 'Other relative', 'friend' => 'Friend', 'colleague' => 'Colleague', 'other' => 'Other',
    ];

    /** Country codes for mobile numbers (the first is the default). */
    /** @deprecated Every country's code is in foundation: Phone::options() / Phone::codes(). Kept for code using it. */
    public const PHONE_CODES = [
        '+91' => 'India (+91)', '+1' => 'USA / Canada (+1)', '+44' => 'UK (+44)', '+971' => 'UAE (+971)',
        '+966' => 'Saudi Arabia (+966)', '+974' => 'Qatar (+974)', '+968' => 'Oman (+968)', '+965' => 'Kuwait (+965)',
        '+973' => 'Bahrain (+973)', '+61' => 'Australia (+61)', '+64' => 'New Zealand (+64)', '+65' => 'Singapore (+65)',
        '+60' => 'Malaysia (+60)', '+880' => 'Bangladesh (+880)', '+977' => 'Nepal (+977)', '+94' => 'Sri Lanka (+94)',
        '+49' => 'Germany (+49)', '+33' => 'France (+33)', '+353' => 'Ireland (+353)', '+31' => 'Netherlands (+31)',
        '+41' => 'Switzerland (+41)', '+46' => 'Sweden (+46)', '+81' => 'Japan (+81)', '+27' => 'South Africa (+27)',
    ];

    /** Most guests one person may bring. */
    public const MAX_GUESTS = 10;

    protected $table = 'event_registrations';

    protected $fillable = [
        'uid',
        'event_id',
        'user_id',
        'status',
        // The time to book: payment details not sent by then, it's cancelled (EventBooking).
        'pay_by',
        'cancel_reason',
        'guests',
        'note',
        'checked_in_at',
        'edit_history',
        'order_id',
        'name',
        'email',
        'phone',
        'gender',
        'meal',
        'attend_mode',
        'online_people',
        'adults',
        'children',
        'veg',
        'non_veg',
        'donation',
        'people',
        'days',
        'source',
        'terms_accepted_at',
        'added_by',
    ];

    protected $casts = [
        'edit_history' => 'array',
        'guests' => 'integer',
        'adults' => 'integer',
        'children' => 'integer',
        'veg' => 'integer',
        'non_veg' => 'integer',
        'online_people' => 'integer',
        'donation' => 'decimal:2',
        'people' => 'array',
        // Schedule: the days they come (event_days ids); null: every day.
        'days' => 'array',
        'terms_accepted_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'pay_by' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $registration) {
            $registration->uid ??= Uid::make();
        });
        // Cancelled: its seats are free for others.
        static::updated(function (self $registration) {
            if ($registration->wasChanged('status') && $registration->status === self::STATUS_CANCELLED) {
                EventSeating::releaseAll([(int) $registration->id]);
                // Schedule: the seats it reserved at sessions too.
                EventSessionReservation::query()->where('registration_id', $registration->id)->delete();
            }
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? Str::headline((string) $this->status);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /** Joining online: chose Online on an "In person and online" event, or the event is online only. */
    public function attendsOnline(): bool
    {
        return $this->event?->attendModeFor($this->attend_mode) === self::ATTEND_ONLINE;
    }

    /** How many of its people join online (the registrant and guests each choose on an "In person and online" event). */
    public function onlineCount(): int
    {
        $everyone = 1 + (int) $this->guests;
        if ($this->event?->isOnline()) {
            return $everyone;
        }
        if (! $this->event?->isHybrid()) {
            return 0;
        }
        // Registered before each person chose: everyone the registrant's way.
        if ((int) $this->online_people === 0 && $this->attendsOnline() && ! $this->choseEach()) {
            return $everyone;
        }

        return min($everyone, (int) $this->online_people);
    }

    /** Anyone in it joining online (they get the link). */
    public function anyOnline(): bool
    {
        return $this->onlineCount() > 0;
    }

    /** "In person", "Online", or "2 in person · 1 online" on an "In person and online" event; null otherwise. */
    public function attendLabel(): ?string
    {
        if (! $this->event?->isHybrid()) {
            return null;
        }
        $online = $this->onlineCount();
        $here = 1 + (int) $this->guests - $online;

        return match (true) {
            $online === 0 => self::ATTEND_MODES[self::ATTEND_IN_PERSON],
            $here === 0 => self::ATTEND_MODES[self::ATTEND_ONLINE],
            default => "{$here} in person · {$online} online",
        };
    }

    /** How this person attends (an entry of people): their own choice, else the registration's. */
    public function attendModeOf(array $person): string
    {
        return $this->event ? $this->event->attendModeFor($person['attend_mode'] ?? $this->attend_mode) : self::ATTEND_IN_PERSON;
    }

    /** Each person's way is kept with them (registered since guests choose for themselves). */
    private function choseEach(): bool
    {
        foreach ((array) $this->people as $person) {
            if (array_key_exists('attend_mode', (array) $person)) {
                return true;
            }
        }

        return false;
    }

    /** The registrant's name: as entered, else the account's. */
    public function displayName(): ?string
    {
        return $this->name ?: $this->user?->name;
    }
}
