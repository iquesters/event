<?php

namespace Iquesters\Event\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * A session of an event (Schedule pack): a talk, a workshop, a match. On one day,
 * in one room, with its speakers. Every ticket holder may come; with a seat limit
 * they reserve a seat first (free).
 *
 * starts_at and ends_at are always the time expected now; the time before "Run the agenda"
 * changed it is in its metas. status is what an organiser pressed (none: planned); what people
 * see right now is state().
 */
class EventAgendaSession extends Model
{
    use HasMetas;

    /** Master data: what was pressed for it. The code works with these keys. */
    public const STATUS_LIST = 'event_agenda_session_status';

    public const STATUS_PLANNED = 'planned';

    public const STATUS_LIVE = 'live';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PLANNED => 'Planned',
        self::STATUS_LIVE => 'Now',
        self::STATUS_ENDED => 'Over',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    /** What people see right now (state()). Soon: its start has passed, but nobody started it yet. */
    public const PLANNED = 'planned';

    public const SOON = 'soon';

    public const NOW = 'now';

    public const OVER = 'over';

    public const CANCELLED = 'cancelled';

    /** Its time before a press changed it, and when it really started and ended. In UTC, as text. */
    public const META_PLANNED_STARTS_AT = 'planned_starts_at';

    public const META_PLANNED_ENDS_AT = 'planned_ends_at';

    public const META_STARTED_AT = 'started_at';

    public const META_ENDED_AT = 'ended_at';

    public const METAS = [self::META_PLANNED_STARTS_AT, self::META_PLANNED_ENDS_AT, self::META_STARTED_AT, self::META_ENDED_AT];

    protected $table = 'event_agenda_sessions';

    protected $fillable = ['uid', 'event_id', 'day_id', 'room_id', 'title', 'description', 'speakers', 'starts_at', 'ends_at', 'capacity', 'online_url', 'status', 'is_fixed', 'created_by', 'updated_by'];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'capacity' => 'integer',
        'status' => MasterStatus::class.':'.self::STATUS_LIST,
        'is_fixed' => 'boolean',
    ];

    /** @var array{0: ?Carbon, 1: bool}|null when it is expected to end, and whether its room is run by hand that day */
    private ?array $expected = null;

    protected static function booted(): void
    {
        static::creating(fn (self $session) => $session->uid ??= Uid::make());
        static::saved(fn (self $session) => $session->expected = null);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(EventDay::class, 'day_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(EventRoom::class, 'room_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(EventAgendaSessionReservation::class, 'session_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventAgendaSessionMeta::class, 'ref_parent');
    }

    /** Seats must be reserved (it has a limit). */
    public function isLimited(): bool
    {
        return $this->capacity !== null;
    }

    /** @return list<string> the speakers' names */
    public function speakerNames(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', (string) $this->speakers) ?: [])));
    }

    /** What was pressed for it: one of STATUSES (nothing yet: planned). */
    public function pressed(): string
    {
        return $this->status ?? self::STATUS_PLANNED;
    }

    /** Its room was run by hand for it: started, perhaps ended. */
    public function wasStarted(): bool
    {
        return in_array($this->pressed(), [self::STATUS_LIVE, self::STATUS_ENDED], true);
    }

    /** A time kept in its metas. */
    public function metaTime(string $key): ?Carbon
    {
        $time = $this->getMeta($key);

        return filled($time) ? Carbon::parse($time, 'UTC') : null;
    }

    /** Its start before it was changed on the day; null: it didn't change. */
    public function plannedStart(): ?Carbon
    {
        return $this->changedFrom(self::META_PLANNED_STARTS_AT, $this->starts_at);
    }

    public function plannedEnd(): ?Carbon
    {
        return $this->changedFrom(self::META_PLANNED_ENDS_AT, $this->ends_at);
    }

    private function changedFrom(string $key, ?Carbon $now): ?Carbon
    {
        $planned = $this->metaTime($key);

        return $planned && $now && ! $planned->equalTo($now) ? $planned : null;
    }

    /** Worked out with the sessions around it (EventSchedule::agenda()); without this it asks for itself. */
    public function expect(?Carbon $end, bool $byHand): static
    {
        $this->expected = [$end, $byHand];

        return $this;
    }

    /** When it is expected to end: its end, else the next one's start in its room, else when the day closes. */
    public function expectedEnd(): ?Carbon
    {
        return $this->expected()[0];
    }

    /** It waits for the organiser: a session of its room was started that day, and the room didn't go on without it. */
    public function runByHand(): bool
    {
        return $this->expected()[1];
    }

    /** @return array{0: ?Carbon, 1: bool} */
    private function expected(): array
    {
        return $this->expected ??= app(EventSchedule::class)->expectationOf($this);
    }

    /**
     * What it is right now. Where nobody runs the agenda it goes by the clock; in a room that is
     * run by hand a session that wasn't started is not over, unless a later one was started and its
     * time has passed. One nobody ended is over some hours after its expected end (setting
     * agenda_end_after_hours).
     */
    public function state(): string
    {
        [$end, $byHand] = $this->expected();
        $end ??= $this->starts_at;

        return match ($this->pressed()) {
            self::STATUS_CANCELLED => self::CANCELLED,
            self::STATUS_ENDED => self::OVER,
            self::STATUS_LIVE => $end->copy()->addHours((int) ConfProvider::from(Module::EVENT)->agenda_end_after_hours)->isPast() ? self::OVER : self::NOW,
            default => match (true) {
                $this->starts_at->isFuture() => self::PLANNED,
                $byHand => self::SOON,
                $end->isPast() => self::OVER,
                default => self::NOW,
            },
        };
    }

    /** state() in the words of the API: planned, live, ended or cancelled. */
    public function shownStatus(): string
    {
        return match ($this->state()) {
            self::NOW => self::STATUS_LIVE,
            self::OVER => self::STATUS_ENDED,
            self::CANCELLED => self::STATUS_CANCELLED,
            default => self::STATUS_PLANNED,
        };
    }

    /** Over, or cancelled: nobody can come any more. */
    public function isOver(): bool
    {
        return in_array($this->state(), [self::OVER, self::CANCELLED], true);
    }
}
