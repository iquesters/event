<?php

namespace Iquesters\Event\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Support\Seat;
use Iquesters\Event\Support\SeatLayout;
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
        $kept = array_filter(array_column($rows, 'uid'));
        foreach ($existing->except($kept) as $gone) {
            if ($this->seated($gone)->exists()) {
                $errors['zones'] = "{$gone->name} has people's seats at an event: it can't be removed.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $venue = DB::transaction(function () use ($venue, $data, $rows, $existing, $kept, $by) {
            $values = array_intersect_key($data, array_flip(['organisation_id', 'name', 'address', 'city', 'maps_url'])) + ['status' => $data['status'] ?? EventVenue::STATUS_ACTIVE, 'updated_by' => $by];
            $venue ? $venue->update($values) : $venue = EventVenue::create($values + ['created_by' => $by]);
            $existing->except($kept)->each->delete();
            foreach ($rows as $sort => $row) {
                $zoneValues = $this->zoneValues($row) + ['sort' => $sort];
                $zone = $existing->get($row['uid'] ?? '');
                $zone ? $zone->update($zoneValues) : $venue->zones()->create($zoneValues);
            }

            return $venue;
        });
        static::logInfo('Venue saved', ['venue' => $venue->uid, 'zones' => count($rows), 'by' => $by]);

        return $venue->fresh('zones');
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
            foreach (['rows' => 2000, 'aisles' => 100, 'blocked' => 1000, 'row_categories' => 500, 'arrangement' => 60, 'gate' => 80, 'floor' => 60, 'category' => 60] as $key => $max) {
                $row[$key] = $str($raw, $key, $max);
            }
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

    /** A zone's columns from a row of the form (validated, or cleaned by preview()). */
    private function zoneValues(array $row): array
    {
        $numbered = $row['kind'] !== EventVenueZone::KIND_OPEN;
        $text = fn (string $key) => trim((string) ($row[$key] ?? '')) ?: null;

        return [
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
        static::logInfo($result['blocked'] ? 'Seat blocked' : 'Seat freed', ['venue' => $venue->uid, 'zone' => $zoneUid, 'seat' => $row.$number, 'by' => $by]);

        return $result;
    }

    /** One zone's row: its seats read, and people's seats there kept. @return array<string, string> */
    private function problems(int $i, array $row, ?EventVenueZone $zone): array
    {
        $at = "zones.{$i}.";
        $layout = null;
        if ($row['kind'] !== EventVenueZone::KIND_OPEN) {
            // The rows first, then the seats kept back, then the rows' categories: each error under its own box.
            $steps = ['rows' => [null, null], 'blocked' => [$row['blocked'] ?? null, null], 'row_categories' => [$row['blocked'] ?? null, $row['row_categories'] ?? null]];
            foreach ($steps as $field => [$blocked, $categories]) {
                try {
                    $layout = SeatLayout::parse($row['rows'] ?? '', $row['aisles'] ?? null, $blocked, $categories);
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

    /** The arrangements of a venue, in order (a venue has at least one). @return string[] */
    public static function arrangements(EventVenue $venue): array
    {
        return $venue->zones->map->arrangementName()->unique()->values()->all();
    }

    /** For the table and the form. */
    public function row(EventVenue $venue): array
    {
        $zones = $venue->zones;
        $size = function (EventVenueZone $zone) {
            try {
                return $zone->capacity();
            } catch (InvalidArgumentException) {
                return 0;
            }
        };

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
            'capacity_label' => number_format($zones->sum($size)).' people',
            'zones' => $zones->map(fn (EventVenueZone $z) => [
                'uid' => $z->uid, 'arrangement' => $z->arrangement, 'name' => $z->name, 'gate' => $z->gate,
                'floor' => $z->floor, 'side' => $z->side, 'category' => $z->category, 'kind' => $z->kind,
                'capacity' => $z->capacity, 'rows' => $z->rows, 'aisles' => $z->aisles, 'blocked' => $z->blocked,
                'row_categories' => $z->row_categories,
            ])->all(),
        ];
    }
}
