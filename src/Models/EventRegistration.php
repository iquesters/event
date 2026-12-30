<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\TicketCode;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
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

    /** @deprecated The genders asked are master data now: genders() (foundation's list "gender", without "Prefer not to say"). */
    public const GENDERS = ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'];

    /** Not "Prefer not to say": a ticket's guest list (and the T-shirts, the rooms) needs one. */
    public const GENDERS_EXCEPT = [PersonGender::NOT_SAID];

    /** The master data list of a guest's relation (MasterList); RELATIONS are its first choices. */
    public const RELATION_LIST = 'relation';

    /** The master data list of the kinds of meal (a super admin adds, renames or hides one); MEALS are its first choices. */
    public const MEAL_LIST = 'meal';

    public const MEALS = ['veg' => 'Veg', 'non_veg' => 'Non-veg'];

    /** How a registration attends an "In person and online" event. */
    public const ATTEND_IN_PERSON = 'in_person';

    public const ATTEND_ONLINE = 'online';

    public const ATTEND_MODES = [self::ATTEND_IN_PERSON => 'In person', self::ATTEND_ONLINE => 'Online'];

    /** A guest's relation to the person registering: the first choices of the list RELATION_LIST (relations() for the ones offered now). */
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

    /** The genders asked now, in the admin's order (master data). @return array<string, string> */
    public static function genders(): array
    {
        return MasterList::choices(PersonGender::LIST, self::GENDERS_EXCEPT);
    }

    /** A guest's relations offered now (master data). @return array<string, string> */
    public static function relations(): array
    {
        return MasterList::choices(self::RELATION_LIST);
    }

    /** The words of a saved kind of meal, also one hidden since; '' for none. */
    public static function mealLabel(?string $key): string
    {
        return (string) MasterList::label(self::MEAL_LIST, $key);
    }

    /** A form field's options of these lists, filled in when the form is served. */
    public static function genderOptions(): array
    {
        return MasterList::from(PersonGender::LIST, self::GENDERS_EXCEPT);
    }

    public static function relationOptions(): array
    {
        return MasterList::from(self::RELATION_LIST);
    }

    /** The words of a saved gender or relation, also one hidden since; '' for none. */
    public static function genderLabel(?string $key): string
    {
        return (string) MasterList::label(PersonGender::LIST, $key);
    }

    public static function relationLabel(?string $key): string
    {
        return (string) MasterList::label(self::RELATION_LIST, $key);
    }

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
        'donation',
        'source',
        'terms_accepted_at',
        'added_by',
    ];

    protected $casts = [
        'guests' => 'integer',
        'adults' => 'integer',
        'children' => 'integer',
        'online_people' => 'integer',
        'donation' => 'decimal:2',
        'terms_accepted_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'pay_by' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $registration) {
            $registration->uid ??= Uid::make();
            $registration->short_code ??= TicketCode::make((int) $registration->event_id);
        });
        // Cancelled: its seats are free for others.
        static::updated(function (self $registration) {
            if ($registration->wasChanged('status') && $registration->status === self::STATUS_CANCELLED) {
                EventSeating::releaseAll([(int) $registration->id]);
                // Schedule: the seats it reserved at sessions too.
                EventAgendaSessionReservation::query()->where('registration_id', $registration->id)->delete();
            }
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** A paid registration's people, the person registering first (event_registration_people). */
    public function persons(): HasMany
    {
        return $this->hasMany(EventRegistrationPerson::class, 'registration_id')->orderBy('position');
    }

    /** Schedule: the days they come (none: every day). */
    public function dayChoices(): HasMany
    {
        return $this->hasMany(EventRegistrationDay::class, 'registration_id');
    }

    /** How many of each kind of meal (none: no meals). */
    public function mealCounts(): HasMany
    {
        return $this->hasMany(EventRegistrationMeal::class, 'registration_id')->orderBy('id');
    }

    /** @return array<string, int> kind of meal => how many */
    public function meals(): array
    {
        return $this->mealCounts->pluck('quantity', 'meal')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Keep these counts in place of the ones it had.
     *
     * @param  array<string, int>  $counts
     */
    public function saveMeals(array $counts): void
    {
        DB::transaction(function () use ($counts) {
            EventRegistrationMeal::query()->where('registration_id', $this->id)->delete();
            foreach (array_filter($counts, fn ($n) => $n > 0) as $meal => $quantity) {
                EventRegistrationMeal::create(['registration_id' => $this->id, 'meal' => (string) $meal, 'quantity' => $quantity]);
            }
        });
        $this->unsetRelation('mealCounts');
    }

    /** The changes made to it, oldest first. */
    public function edits(): HasMany
    {
        return $this->hasMany(EventRegistrationEdit::class, 'registration_id')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Each person as an array (name, email, phone, gender, meal, attend_mode, age_group,
     * relation, member, member_details, member_input, ticket_id, role, ticket, seat …), the
     * person registering first. [] for a free registration (it keeps only how many come).
     *
     * @return list<array<string, mixed>>
     */
    public function peopleList(): array
    {
        if (! $this->exists) {
            return [];
        }
        if (! $this->relationLoaded('persons')) {
            $this->load('persons.metas');
        }

        return $this->persons->map(fn (EventRegistrationPerson $person) => $person->toPerson())->values()->all();
    }

    /** Does it keep each person (a paid registration)? */
    public function hasPeople(): bool
    {
        return $this->peopleList() !== [];
    }

    /**
     * Keep these people (in this order) in place of the ones it had.
     *
     * @param  array<int, array<string, mixed>>  $people
     */
    public function savePeople(array $people): void
    {
        DB::transaction(function () use ($people) {
            EventRegistrationPerson::query()->where('registration_id', $this->id)->delete();
            foreach (array_values(array_filter($people, 'is_array')) as $position => $person) {
                [$columns, $metas] = EventRegistrationPerson::split($person, $position);
                $row = EventRegistrationPerson::create($columns + ['registration_id' => $this->id]);
                foreach ($metas as $key => $value) {
                    EventRegistrationPersonMeta::create(['ref_parent' => $row->id, 'meta_key' => $key, 'meta_value' => $value, 'created_by' => Author::current(), 'updated_by' => Author::current()]);
                }
            }
        });
        $this->unsetRelation('persons');
    }

    /** @return ?list<int> the ids of the days they come; null: every day */
    public function dayIds(): ?array
    {
        if (! $this->exists) {
            return null;
        }
        $ids = $this->dayChoices->pluck('day_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        return $ids === [] ? null : $ids;
    }

    /** @param ?array<int, int> $dayIds null or none: every day */
    public function saveDays(?array $dayIds): void
    {
        $dayIds = array_values(array_unique(array_map('intval', (array) $dayIds)));
        DB::transaction(function () use ($dayIds) {
            EventRegistrationDay::query()->where('registration_id', $this->id)->whereNotIn('day_id', $dayIds ?: [0])->delete();
            $had = EventRegistrationDay::query()->where('registration_id', $this->id)->pluck('day_id')->map(fn ($id) => (int) $id)->all();
            foreach (array_diff($dayIds, $had) as $dayId) {
                EventRegistrationDay::create(['registration_id' => $this->id, 'day_id' => $dayId]);
            }
        });
        $this->unsetRelation('dayChoices');
    }

    /**
     * Note a change in its history (the registration card shows it).
     *
     * @param  array<int, string>  $changes  one change each, in words
     */
    public function recordEdit(array $changes, ?int $by, ?string $byName, bool $admin): void
    {
        $changes = array_values(array_filter(array_map(fn ($c) => trim(str_replace(["\r", "\n"], ' ', (string) $c)), $changes), fn ($c) => $c !== ''));
        if ($changes === []) {
            return;
        }
        EventRegistrationEdit::create(['registration_id' => $this->id, 'user_id' => $by, 'by_name' => $byName, 'admin' => $admin, 'what_changed' => implode("\n", $changes)]);
        $this->unsetRelation('edits');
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
        foreach ($this->peopleList() as $person) {
            if (array_key_exists('attend_mode', (array) $person)) {
                return true;
            }
        }

        return false;
    }

    /** The ticket's 6-character code (TicketCode). One made by the version before, while this one was put online, gets its code now. */
    public function shortCode(): string
    {
        if (! $this->short_code) {
            self::query()->whereKey($this->id)->whereNull('short_code')->toBase()->update(['short_code' => TicketCode::make((int) $this->event_id)]);
            $this->setAttribute('short_code', self::query()->whereKey($this->id)->value('short_code'))->syncOriginalAttribute('short_code');
        }

        return (string) $this->short_code;
    }

    /** The registrant's name: as entered, else the account's. */
    public function displayName(): ?string
    {
        return $this->name ?: $this->user?->name;
    }
}
