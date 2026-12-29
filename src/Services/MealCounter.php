<?php

namespace Iquesters\Event\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventMealServingItem;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRegistrationMeal;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Foundation\Support\MasterList;

/**
 * Food at an event: how many meals were booked, given and are left, by kind. One meal for each
 * person who booked one, for the whole event, also one of several days.
 */
class MealCounter
{
    /**
     * What this registration may still get. The total is a limit too: someone who ate a veg meal
     * and then changed to non-veg gets no second one.
     *
     * @return array{kinds: array<string, int>, total: int} kind => how many, those left only
     */
    public function left(EventRegistration $registration): array
    {
        $booked = $registration->meals();
        $given = $this->given(fn (Builder $q) => $q->where('registration_id', $registration->id));
        $kinds = [];
        foreach ($booked as $kind => $quantity) {
            $kinds[$kind] = max(0, $quantity - ($given[$kind] ?? 0));
        }

        return ['kinds' => array_filter($kinds), 'total' => min(array_sum($kinds), max(0, array_sum($booked) - array_sum($given)))];
    }

    /** When it last got food. */
    public function givenAt(EventRegistration $registration): ?Carbon
    {
        $at = EventMealServing::query()->where('registration_id', $registration->id)->where('status', self::givenId())->max('given_at');

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * The event's numbers, by kind: every kind offered now, and any other that was booked or given.
     *
     * @return list<array{meal: string, label: string, given: int, booked: int}>
     */
    public function totals(Event $event): array
    {
        $booked = EventRegistrationMeal::query()
            ->whereHas('registration', fn (Builder $q) => $q->where('event_id', $event->id)->where('status', EventRegistration::STATUS_REGISTERED))
            ->groupBy('meal')->selectRaw('meal, sum(quantity) as total')->pluck('total', 'meal')->map(fn ($n) => (int) $n)->all();
        $given = $this->given(fn (Builder $q) => $q->whereHas('registration', fn (Builder $r) => $r->where('event_id', $event->id)));

        return array_map(fn (string $kind) => [
            'meal' => $kind,
            'label' => EventRegistration::mealLabel($kind),
            'given' => $given[$kind] ?? 0,
            'booked' => $booked[$kind] ?? 0,
        ], array_map('strval', array_keys(EventMeals::kinds() + $booked + $given)));
    }

    /**
     * @param  callable(Builder): mixed  $of  which scans
     * @return array<string, int> kind => how many were given
     */
    private function given(callable $of): array
    {
        return EventMealServingItem::query()
            ->whereHas('serving', function (Builder $q) use ($of) {
                $q->where('status', self::givenId());
                $of($q);
            })
            ->groupBy('meal')->selectRaw('meal, sum(quantity) as total')->pluck('total', 'meal')->map(fn ($n) => (int) $n)->all();
    }

    private static function givenId(): int
    {
        return MasterList::id(EventMealServing::STATUS_LIST, EventMealServing::GIVEN);
    }
}
