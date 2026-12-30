<?php

namespace Iquesters\Event\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueStage;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\PageWarnings;
use Iquesters\Event\Support\Seat;
use Iquesters\Event\Support\SeatLayout;
use Iquesters\Event\Support\VenueCard;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Saving a venue and its zones (form event-venue). A zone where someone has a
 * seat at an event keeps it: it can't be removed, change kind, lose that seat
 * or hold fewer people than it has.
 */
class EventVenues
{
    use Loggable;

    public const MAX_ZONES = 30;

    /** @param int[] $organisationIds the organisations the person manages */
    public function rules(array $organisationIds): array
    {
        return [
            'organisation_id' => ['required', 'integer', Rule::in($organisationIds)],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:100'],
            'maps_url' => ['nullable', 'url:http,https', 'max:500'],
            'status' => ['nullable', Rule::in([EventVenue::STATUS_ACTIVE, EventVenue::STATUS_INACTIVE])],
            'zones' => ['required', 'array', 'min:1', 'max:'.self::MAX_ZONES],
            'zones.*.uid' => ['nullable', 'string', 'max:40'],
            'zones.*.arrangement' => ['nullable', 'string', 'max:60'],
            'zones.*.name' => ['required', 'string', 'max:80'],
            'zones.*.gate' => ['nullable', 'string', 'max:80'],
            'zones.*.floor' => ['nullable', 'string', 'max:60'],
            'zones.*.side' => ['nullable', Rule::in(['', ...array_keys(EventVenueZone::SIDES)])],
            'zones.*.category' => ['nullable', 'string', 'max:60', 'not_regex:/^cat:/i'],
            'zones.*.kind' => ['required', Rule::in(array_keys(EventVenueZone::KINDS))],
            'zones.*.capacity' => ['nullable', 'integer', 'min:1', 'max:100000', 'required_if:zones.*.kind,'.EventVenueZone::KIND_OPEN],
            'zones.*.rows' => ['nullable', 'string', 'max:2000', 'required_if:zones.*.kind,'.EventVenueZone::KIND_NUMBERED.','.EventVenueZone::KIND_TABLES],
            'zones.*.aisles' => ['nullable', 'string', 'max:100'],
            'zones.*.blocked' => ['nullable', 'string', 'max:1000'],
            'zones.*.row_categories' => ['nullable', 'string', 'max:500'],
            // Placed on the plan (the layout editor; the form keeps what it doesn't send).
            'zones.*.pos_x' => ['nullable', 'numeric', 'min:-1000', 'max:10000'],
            'zones.*.pos_y' => ['nullable', 'numeric', 'min:-1000', 'max:10000'],
            'zones.*.angle' => ['nullable', 'integer', 'min:-180', 'max:180'],
            'zones.*.row_offsets' => ['nullable', 'string', 'max:500'],
            'zones.*.curve' => ['nullable', Rule::in(['', ...array_keys(EventVenueZone::CURVES)])],
        ];
    }

    public function messages(): array
    {
        return [
            'organisation_id.in' => "You don't manage that organisation.",
            'zones.required' => 'Add at least one zone (e.g. Stalls, or Lawn for open seating).',
            'zones.*.capacity.required_if' => 'How many people does it hold?',
            'zones.*.rows.required_if' => 'Write the rows and seats, e.g. A-C: 10 (tables: 1-10: 8).',
            'maps_url.url' => 'Paste the link from Google Maps (it starts with https://).',
        ];
    }

    /**
     * @param  array  $data  validated by rules()
     *
     * @throws ValidationException with what is wrong, by field
     */
    public function save(?EventVenue $venue, array $data, int $by): EventVenue
    {
        $rows = array_values($data['zones']);
        $existing = $venue ? $venue->zones()->get()->keyBy('uid') : collect();
        $errors = [];
        $names = [];
        foreach ($rows as $i => $row) {
            $zone = $existing->get($row['uid'] ?? '');
            $errors += $this->problems($i, $row, $zone);
            // A zone's name once in each arrangement (Stalls in Theatre, and in Round tables).
            $key = mb_strtolower((trim((string) ($row['arrangement'] ?? '')) ?: EventVenueZone::STANDARD).'|'.trim((string) $row['name']));
            if (isset($names[$key])) {
                $errors["zones.{$i}.name"] ??= 'Two zones have the same name'.(trim((string) ($row['arrangement'] ?? '')) !== '' ? ' in '.trim($row['arrangement']) : '').'.';
            }
            $names[$key] = true;
            if ($zone && $zone->arrangementName() !== (trim((string) ($row['arrangement'] ?? '')) ?: EventVenueZone::STANDARD) && $this->usedBy($zone)->exists()) {
                $errors["zones.{$i}.arrangement"] ??= "{$zone->name} is used by an event as part of {$zone->arrangementName()}: it stays there.";
            }
        }
        $kept = array_values(array_filter(array_column($rows, 'uid')));
        // The zones the form no longer has. (Not except(): on models it compares their ids, not these uids.)
        $gone = $existing->filter(fn (EventVenueZone $zone) => ! in_array($zone->uid, $kept, true));
        foreach ($gone as $zone) {
            if ($this->seated($zone)->exists()) {
                $errors['zones'] = "{$zone->name} has people's seats at an event: it can't be removed.";
            }
        }
        if ($venue && ! $errors) {
            $errors = $this->ticketProblems($venue, $rows, $existing, $gone);
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $removed = $existing->filter(fn (EventVenueZone $zone) => ! in_array($zone->uid, $kept, true));
        $old = $venue ? clone $venue : null;
        $zonesChanged = 0;
        $venue = DB::transaction(function () use ($venue, $data, $rows, $existing, $removed, $by, &$zonesChanged) {
            $values = array_intersect_key($data, array_flip(['organisation_id', 'name', 'address', 'city', 'maps_url'])) + ['status' => $data['status'] ?? EventVenue::STATUS_ACTIVE, 'updated_by' => $by];
            $venue ? $venue->update($values) : $venue = EventVenue::create($values + ['created_by' => $by]);
            $removed->each->delete();
            foreach ($rows as $sort => $row) {
                $zoneValues = $this->zoneValues($row) + ['sort' => $sort];
                $zone = $existing->get($row['uid'] ?? '');
                $zone ? $zone->update($zoneValues) : $venue->zones()->create($zoneValues);
                $zonesChanged += $zone && ! $zone->wasChanged() ? 0 : 1;
            }

            return $venue;
        });
        $this->recordSaved($venue, $old, [$existing->count(), count($rows)], $zonesChanged + $removed->count(), $by);
        static::logInfo('Venue saved', ['venue' => $venue->uid, 'zones' => count($rows), 'by' => $by]);

        return $venue->fresh('zones');
    }

    /** @param  array{0: int, 1: int}  $zones  how many it had, and has */
    private function recordSaved(EventVenue $venue, ?EventVenue $old, array $zones, int $zonesChanged, int $by): void
    {
        $organisationId = (int) $venue->organisation_id;
        if (! $old) {
            ActivityLog::record('event.venue_created', $venue, ['name' => $venue->name, 'city' => $venue->city, 'zones' => $zones[1]], $organisationId, $by);

            return;
        }
        $shown = ['name', 'city', 'status', 'organisation_id'];
        $changed = array_diff(array_keys($venue->getChanges()), ['updated_at', 'updated_by']);
        $changes = $zones[0] !== $zones[1] ? ['zones' => $zones] : [];
        foreach (array_intersect($shown, $changed) as $field) {
            $changes[$field] = [$old->getAttribute($field), $venue->getAttribute($field)];
        }
        EventActivity::changed('event.venue_changed', $venue, $changes, [
            'zones_changed' => $zonesChanged ?: null,
            'also_changed' => array_values(array_diff($changed, $shown)) ?: null,
        ], $organisationId, $by, $zonesChanged > 0);
    }

    /**
     * A venue as typed so far, not saved (the venue form's live seat plan): the
     * zones that can be drawn, and a line for each one that can't yet
     * ("Stalls: write its rows, e.g. A-C: 10").
     *
     * @return array{venue: EventVenue, problems: string[]}
     */
    public function preview(array $input): array
    {
        $str = fn (array $row, string $key, int $max) => is_scalar($row[$key] ?? null) ? mb_substr(trim((string) $row[$key]), 0, $max) : '';
        $venue = new EventVenue(['name' => $str($input, 'name', 255) ?: 'Your venue']);
        $rows = array_slice(array_values(array_filter((array) ($input['zones'] ?? []), 'is_array')), 0, self::MAX_ZONES);
        $zones = collect();
        $problems = [];
        foreach ($rows as $i => $raw) {
            $kind = array_key_exists($str($raw, 'kind', 20), EventVenueZone::KINDS) ? $str($raw, 'kind', 20) : EventVenueZone::KIND_NUMBERED;
            $side = $str($raw, 'side', 20);
            $row = [
                'kind' => $kind,
                'name' => $str($raw, 'name', 80) ?: 'Zone '.($i + 1),
                'capacity' => min(100000, max(0, (int) $str($raw, 'capacity', 7))),
                'side' => array_key_exists($side, EventVenueZone::SIDES) ? $side : '',
            ];
            foreach (['rows' => 2000, 'aisles' => 100, 'blocked' => 1000, 'row_categories' => 500, 'arrangement' => 60, 'gate' => 80, 'floor' => 60, 'category' => 60, 'row_offsets' => 500, 'curve' => 10] as $key => $max) {
                $row[$key] = $str($raw, $key, $max);
            }
            $row['curve'] = array_key_exists($row['curve'], EventVenueZone::CURVES) ? $row['curve'] : '';
            $row['angle'] = is_numeric($raw['angle'] ?? null) ? max(-180, min(180, (int) $raw['angle'])) : null;
            if ($kind === EventVenueZone::KIND_OPEN ? $row['capacity'] < 1 : $row['rows'] === '') {
                $problems[] = $row['name'].': '.($kind === EventVenueZone::KIND_OPEN ? 'how many people does it hold?' : 'write its rows, e.g. A-C: 10 (tables: 1-10: 8).');

                continue;
            }
            if ($wrong = $this->problems($i, $row, null)) {
                $problems[] = $row['name'].': '.reset($wrong);

                continue;
            }
            $zone = new EventVenueZone($this->zoneValues($row) + ['sort' => $i]);
            $zone->uid = 'preview-'.$i;
            $zones->push($zone);
        }
        $venue->setRelation('zones', $zones);

        return ['venue' => $venue, 'problems' => $problems];
    }

    /**
     * A zone's columns from a row of the form (validated, or cleaned by preview()). Its place on
     * the plan (pos_x, pos_y) only when sent: the venue form doesn't send it, and keeps it.
     */
    private function zoneValues(array $row): array
    {
        $numbered = $row['kind'] !== EventVenueZone::KIND_OPEN;
        $text = fn (string $key) => trim((string) ($row[$key] ?? '')) ?: null;
        $placed = [];
        foreach (['pos_x', 'pos_y'] as $key) {
            if (array_key_exists($key, $row)) {
                $placed[$key] = is_numeric($row[$key]) ? round((float) $row[$key], 1) : null;
            }
        }

        return $placed + [
            'angle' => is_numeric($row['angle'] ?? null) && (int) $row['angle'] !== 0 ? (int) $row['angle'] : null,
            'row_offsets' => $row['kind'] === EventVenueZone::KIND_NUMBERED ? $text('row_offsets') : null,
            'curve' => $text('curve'),
            'arrangement' => $text('arrangement'),
            'name' => trim($row['name']),
            'gate' => $text('gate'),
            'floor' => $text('floor'),
            'side' => $text('side'),
            'category' => $text('category'),
            'kind' => $row['kind'],
            'capacity' => $numbered ? null : (int) $row['capacity'],
            'rows' => $numbered ? trim((string) $row['rows']) : null,
            // Aisles are between seats in rows; tables have none.
            'aisles' => $row['kind'] === EventVenueZone::KIND_NUMBERED ? $text('aisles') : null,
            'blocked' => $numbered ? $text('blocked') : null,
            'row_categories' => $numbered ? $text('row_categories') : null,
        ];
    }

    /**
     * A click on a seat of the venue's plan: nobody can choose it now, or people
     * can again. The zone's "Seats nobody can choose" is written again to match.
     * A seat someone has at an event stays theirs; one kept for someone still
     * registering goes back (they are asked to choose another).
     *
     * @return array{blocked: bool, label: string, text: string, capacity: int}
     *
     * @throws ValidationException
     */
    public function toggleSeat(EventVenue $venue, string $zoneUid, string $row, int $number, int $by): array
    {
        $row = strtoupper(trim($row));
        $result = DB::transaction(function () use ($venue, $zoneUid, $row, $number, $by) {
            $zone = $venue->zones()->where('uid', $zoneUid)->lockForUpdate()->first();
            if (! $zone || ! $zone->isNumbered() || ! $zone->layout()->has($row, $number)) {
                throw ValidationException::withMessages(['seat' => 'That seat isn\'t in this venue any more: reload the page.']);
            }
            $seat = new Seat($zone, $row, $number);
            $block = ! $zone->layout()->isBlocked($row, $number);
            $here = fn ($q) => $q->where('zone_id', $zone->id)->where('seat_row', $row)->where('seat_number', $number);
            if ($block && $this->seated($zone)->where('seat_row', $row)->where('seat_number', $number)->exists()) {
                throw ValidationException::withMessages(['seat' => "{$seat->label()} is someone's seat at an event: it can't be blocked."]);
            }
            $text = $zone->layout()->blockedWith($row, $number, $block);
            if (mb_strlen($text) > 1000) {
                throw ValidationException::withMessages(['seat' => 'That is too many single seats to keep: block whole rows instead (in the venue\'s zones).']);
            }
            if ($block) {
                EventPlace::query()->where($here)->whereNull('registration_id')->delete();
            }
            $zone->update(['blocked' => $text !== '' ? $text : null]);
            $venue->updated_by = $by;
            $venue->touch();

            return ['blocked' => $block, 'label' => $seat->label(), 'text' => $text, 'capacity' => $zone->capacity()];
        });
        ActivityLog::record($result['blocked'] ? 'event.seat_blocked' : 'event.seat_freed', $venue, ['zone' => $zoneUid, 'seat' => $row.$number], (int) $venue->organisation_id, $by);
        static::logInfo($result['blocked'] ? 'Seat blocked' : 'Seat freed', ['venue' => $venue->uid, 'zone' => $zoneUid, 'seat' => $row.$number, 'by' => $by]);

        return $result;
    }

    /**
     * Tickets of events not over yet that are for a zone this save removes, or for a price
     * category no zone would have any more: they'd be for no seats.
     *
     * @param  Collection<string, EventVenueZone>  $existing  the venue's zones now
     * @param  Collection<string, EventVenueZone>  $gone  those the form no longer has
     * @return array<string, string>
     */
    private function ticketProblems(EventVenue $venue, array $rows, Collection $existing, Collection $gone): array
    {
        $after = collect($rows)->map(fn (array $row) => new EventVenueZone($this->zoneValues($row)));
        // The categories of one arrangement's zones, in lower case (an event without one: the first).
        $categories = function (Collection $zones, ?string $arrangement) {
            $name = $arrangement ?? $zones->first()?->arrangementName();

            return $zones->filter(fn (EventVenueZone $z) => strcasecmp($z->arrangementName(), (string) $name) === 0)
                ->flatMap(fn (EventVenueZone $z) => $z->categories())->map(fn ($c) => mb_strtolower($c))->unique()->all();
        };
        $errors = [];
        $events = Event::query()->where('venue_id', $venue->id)->where('status', '!=', Event::STATUS_CANCELLED)->get()
            ->reject(fn (Event $event) => $event->isPast());
        foreach ($events as $event) {
            foreach (\Iquesters\Event\Support\EventProducts::ticketRows($event) as $ticket) {
                $for = (string) ($ticket['zone'] ?? '');
                $ticketName = (string) ($ticket['name'] ?? 'A ticket');
                if (str_starts_with($for, 'cat:')) {
                    $category = mb_strtolower(substr($for, 4));
                    if (in_array($category, $categories($existing->values(), $event->venue_arrangement), true) && ! in_array($category, $categories($after, $event->venue_arrangement), true)) {
                        $errors['zones'] ??= "\"{$ticketName}\" of {$event->title} is for ".substr($for, 4).' seats: keep that price category, or change the ticket first.';
                    }
                } elseif ($for !== '' && $gone->has($for)) {
                    $errors['zones'] ??= "\"{$ticketName}\" of {$event->title} is for {$gone[$for]->name}: it can't be removed. Change the ticket first.";
                }
            }
        }

        return $errors;
    }

    /** One zone's row: its seats read, and people's seats there kept. @return array<string, string> */
    private function problems(int $i, array $row, ?EventVenueZone $zone): array
    {
        $at = "zones.{$i}.";
        $layout = null;
        if ($row['kind'] !== EventVenueZone::KIND_OPEN) {
            // The rows first, then the seats kept back, then the rows' categories: each error under its own box.
            $offsets = $row['kind'] === EventVenueZone::KIND_NUMBERED ? ($row['row_offsets'] ?? null) : null;
            $steps = ['rows' => [null, null, null], 'blocked' => [$row['blocked'] ?? null, null, null], 'row_categories' => [$row['blocked'] ?? null, $row['row_categories'] ?? null, null],
                'row_offsets' => [$row['blocked'] ?? null, $row['row_categories'] ?? null, $offsets]];
            foreach ($steps as $field => [$blocked, $categories, $rowOffsets]) {
                try {
                    $layout = SeatLayout::parse($row['rows'] ?? '', $row['aisles'] ?? null, $blocked, $categories, $rowOffsets);
                } catch (InvalidArgumentException $e) {
                    return [$at.$field => $e->getMessage()];
                }
            }
        }
        if (! $zone) {
            return [];
        }
        $seated = $this->seated($zone);
        if ($zone->isNumbered() !== ($row['kind'] !== EventVenueZone::KIND_OPEN) && (clone $seated)->exists()) {
            return [$at.'kind' => "People have seats in {$zone->name}: it stays ".strtolower(EventVenueZone::KINDS[$zone->kind]).'.'];
        }
        if (! $layout) {
            $most = (int) (clone $seated)->selectRaw('count(*) as n')->groupBy('event_id')->orderByDesc('n')->value('n');

            return $most > (int) $row['capacity'] ? [$at.'capacity' => "{$most} people have places in {$zone->name} at an event: it must hold at least that many."] : [];
        }
        foreach ((clone $seated)->get(['seat_row', 'seat_number']) as $place) {
            if (! $layout->has((string) $place->seat_row, (int) $place->seat_number) || $layout->isBlocked((string) $place->seat_row, (int) $place->seat_number)) {
                return [$at.'rows' => "Seat {$place->seat_row}{$place->seat_number} in {$zone->name} is someone's at an event: keep it."];
            }
        }

        return [];
    }

    private function seated(EventVenueZone $zone)
    {
        return EventPlace::query()->where('zone_id', $zone->id)->whereNotNull('registration_id');
    }

    /** Events at the venue with this zone's arrangement (their passes or seats may be for it). */
    private function usedBy(EventVenueZone $zone)
    {
        $arrangement = $zone->arrangementName();

        return Event::query()->where('venue_id', $zone->venue_id)->where(fn ($q) => $arrangement === EventVenueZone::STANDARD
            ? $q->whereNull('venue_arrangement')->orWhere('venue_arrangement', $arrangement)
            : $q->where('venue_arrangement', $arrangement));
    }

    /** The layout editor's rules: one arrangement's stage, and its blocks' places on their floors. */
    public function layoutRules(): array
    {
        return [
            'arrangement' => ['required', 'string', 'max:60'],
            'stage' => ['nullable', 'array'],
            'stage.x' => ['required_with:stage', 'numeric', 'min:-1000', 'max:10000'],
            'stage.y' => ['required_with:stage', 'numeric', 'min:-1000', 'max:10000'],
            'stage.w' => ['nullable', 'numeric', 'min:2', 'max:1000'],
            'stage.angle' => ['nullable', 'integer', 'min:-180', 'max:180'],
            'stage.shape' => ['nullable', Rule::in(array_keys(EventVenue::STAGE_SHAPES))],
            'stage.label' => ['nullable', 'string', 'max:40'],
            'zones' => ['present', 'array', 'max:'.self::MAX_ZONES],
            'zones.*.uid' => ['required', 'string', 'max:40'],
            'zones.*.x' => ['nullable', 'numeric', 'min:-1000', 'max:10000'],
            'zones.*.y' => ['nullable', 'numeric', 'min:-1000', 'max:10000'],
            'zones.*.angle' => ['nullable', 'integer', 'min:-180', 'max:180'],
        ];
    }

    /**
     * The layout editor's Save: where one arrangement's blocks are (null x/y: placed by itself
     * again) and its stage. Only those; the rest of the venue stays as it is.
     *
     * @param  array  $data  validated by layoutRules()
     *
     * @throws ValidationException when a block isn't in that arrangement
     */
    public function saveLayout(EventVenue $venue, array $data, int $by): EventVenue
    {
        $arrangement = trim($data['arrangement']);
        $zones = $venue->zones()->get()->filter(fn (EventVenueZone $z) => strcasecmp($z->arrangementName(), $arrangement) === 0)->keyBy('uid');
        if ($zones->isEmpty()) {
            throw ValidationException::withMessages(['arrangement' => "{$venue->name} isn't set up as {$arrangement}."]);
        }
        foreach ($data['zones'] as $i => $row) {
            if (! $zones->has($row['uid'])) {
                throw ValidationException::withMessages(["zones.{$i}.uid" => "That block isn't part of {$arrangement}."]);
            }
        }

        DB::transaction(function () use ($venue, $data, $zones, $arrangement, $by) {
            foreach ($data['zones'] as $row) {
                $placed = is_numeric($row['x'] ?? null) && is_numeric($row['y'] ?? null);
                $zones[$row['uid']]->update([
                    'pos_x' => $placed ? round((float) $row['x'], 1) : null,
                    'pos_y' => $placed ? round((float) $row['y'], 1) : null,
                    'angle' => is_numeric($row['angle'] ?? null) && (int) $row['angle'] !== 0 ? (int) $row['angle'] : null,
                ]);
            }
            $key = $zones->first()->arrangementName();
            if (! empty($data['stage'])) {
                $stage = $data['stage'];
                EventVenueStage::query()->updateOrCreate(['venue_id' => $venue->id, 'arrangement' => $key], [
                    'x' => round((float) $stage['x'], 1), 'y' => round((float) $stage['y'], 1), 'w' => round((float) ($stage['w'] ?? 20), 1),
                    'angle' => (int) ($stage['angle'] ?? 0), 'shape' => $stage['shape'] ?? 'front', 'label' => mb_substr(trim((string) ($stage['label'] ?? '')) ?: 'Stage', 0, 60),
                ]);
            } else {
                EventVenueStage::query()->where('venue_id', $venue->id)->where('arrangement', $key)->delete();
            }
            $venue->update(['updated_by' => $by]);
            $venue->unsetRelation('stages');
        });
        ActivityLog::record('event.layout_changed', $venue, ['arrangement' => $arrangement, 'blocks' => count($data['zones'])], (int) $venue->organisation_id, $by);
        static::logInfo('Venue layout saved', ['venue' => $venue->uid, 'arrangement' => $arrangement, 'by' => $by]);

        return $venue->fresh('zones');
    }

    /** The arrangements of a venue, in order (a venue has at least one). @return string[] */
    public static function arrangements(EventVenue $venue): array
    {
        return $venue->zones->map->arrangementName()->unique()->values()->all();
    }

    /** The opened venue, for the component venue.details: its zones too, ready to read. */
    public function record(EventVenue $venue): array
    {
        return $this->row($venue) + VenueCard::details($venue, fn (EventVenueZone $zone) => $this->zoneSize($zone));
    }

    /** How many people a zone holds; 0 when its rows can't be read. */
    private function zoneSize(EventVenueZone $zone): int
    {
        try {
            return $zone->capacity();
        } catch (InvalidArgumentException $e) {
            PageWarnings::once('zone-size', 'The seats of a venue\'s zone can\'t be read: shown as 0', $e, ['venue' => $zone->venue_id, 'zone' => $zone->uid]);

            return 0;
        }
    }

    /** For the table and the form. */
    public function row(EventVenue $venue): array
    {
        $zones = $venue->zones;
        $size = fn (EventVenueZone $zone) => $this->zoneSize($zone);
        // Set up in one of several ways at a time: what the biggest of them holds.
        $holds = $zones->groupBy(fn (EventVenueZone $z) => $z->arrangementName())->map(fn ($group) => $group->sum($size));

        return [
            'uid' => $venue->uid,
            'organisation_id' => $venue->organisation_id,
            'organisation' => $venue->organisation?->name,
            'name' => $venue->name,
            'address' => $venue->address,
            'city' => $venue->city,
            'maps_url' => $venue->maps_url,
            'status' => $venue->status,
            'status_label' => $venue->status === EventVenue::STATUS_ACTIVE ? 'In use' : 'Not in use',
            'zones_label' => $zones->map(fn (EventVenueZone $z) => $z->name.' '.number_format($size($z)))->implode(' · '),
            'capacity_label' => ($holds->count() > 1 ? 'Up to ' : '').number_format((int) $holds->max()).' people',
            ...VenueCard::row($venue),
            'zones' => $zones->map(fn (EventVenueZone $z) => [
                'uid' => $z->uid, 'arrangement' => $z->arrangement, 'name' => $z->name, 'gate' => $z->gate,
                'floor' => $z->floor, 'side' => $z->side, 'category' => $z->category, 'kind' => $z->kind,
                'capacity' => $z->capacity, 'rows' => $z->rows, 'aisles' => $z->aisles, 'blocked' => $z->blocked,
                'row_categories' => $z->row_categories, 'angle' => $z->angle, 'row_offsets' => $z->row_offsets, 'curve' => $z->curve,
            ])->all(),
        ];
    }
}
