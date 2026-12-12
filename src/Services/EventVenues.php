<?php

namespace Iquesters\Event\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;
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
            'zones.*.name' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'zones.*.gate' => ['nullable', 'string', 'max:80'],
            'zones.*.kind' => ['required', Rule::in(array_keys(EventVenueZone::KINDS))],
            'zones.*.capacity' => ['nullable', 'integer', 'min:1', 'max:100000', 'required_if:zones.*.kind,'.EventVenueZone::KIND_OPEN],
            'zones.*.rows' => ['nullable', 'string', 'max:2000', 'required_if:zones.*.kind,'.EventVenueZone::KIND_NUMBERED],
            'zones.*.aisles' => ['nullable', 'string', 'max:100'],
            'zones.*.blocked' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'organisation_id.in' => "You don't manage that organisation.",
            'zones.required' => 'Add at least one zone (e.g. Stalls, or Lawn for open seating).',
            'zones.*.name.distinct' => 'Two zones have the same name.',
            'zones.*.capacity.required_if' => 'How many people does it hold?',
            'zones.*.rows.required_if' => 'Write the rows and seats, e.g. A-C: 10.',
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
        foreach ($rows as $i => $row) {
            $zone = $existing->get($row['uid'] ?? '');
            $errors += $this->problems($i, $row, $zone);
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
                $numbered = $row['kind'] === EventVenueZone::KIND_NUMBERED;
                $zoneValues = [
                    'name' => trim($row['name']),
                    'gate' => trim((string) ($row['gate'] ?? '')) ?: null,
                    'kind' => $row['kind'],
                    'capacity' => $numbered ? null : (int) $row['capacity'],
                    'rows' => $numbered ? trim((string) $row['rows']) : null,
                    'aisles' => $numbered ? (trim((string) ($row['aisles'] ?? '')) ?: null) : null,
                    'blocked' => $numbered ? (trim((string) ($row['blocked'] ?? '')) ?: null) : null,
                    'sort' => $sort,
                ];
                $zone = $existing->get($row['uid'] ?? '');
                $zone ? $zone->update($zoneValues) : $venue->zones()->create($zoneValues);
            }

            return $venue;
        });
        static::logInfo('Venue saved', ['venue' => $venue->uid, 'zones' => count($rows), 'by' => $by]);

        return $venue->fresh('zones');
    }

    /** One zone's row: its seats read, and people's seats there kept. @return array<string, string> */
    private function problems(int $i, array $row, ?EventVenueZone $zone): array
    {
        $at = "zones.{$i}.";
        $layout = null;
        if ($row['kind'] === EventVenueZone::KIND_NUMBERED) {
            // The rows first, then the seats kept back: each error under its own box.
            foreach (['rows' => null, 'blocked' => $row['blocked'] ?? null] as $field => $blocked) {
                try {
                    $layout = SeatLayout::parse($row['rows'] ?? '', $row['aisles'] ?? null, $blocked);
                } catch (InvalidArgumentException $e) {
                    return [$at.$field => $e->getMessage()];
                }
            }
        }
        if (! $zone) {
            return [];
        }
        $seated = $this->seated($zone);
        if ($zone->kind !== $row['kind'] && (clone $seated)->exists()) {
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
                'uid' => $z->uid, 'name' => $z->name, 'gate' => $z->gate, 'kind' => $z->kind,
                'capacity' => $z->capacity, 'rows' => $z->rows, 'aisles' => $z->aisles, 'blocked' => $z->blocked,
            ])->all(),
        ];
    }
}
