<?php

namespace Iquesters\Event\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventMealServingItem;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRegistrationMeal;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\PassPeople;
use Iquesters\Foundation\Support\MasterList;

/**
 * Food at an event: who on a pass got their meal, and how many meals were booked and given, by
 * kind. One meal for each person who booked one, for the whole event, also one of several days.
 */
class MealCounter
{
    /** The meals this registration got, the first one first. @return Collection<int, EventMealServingItem> */
    public function given(EventRegistration $registration): Collection
    {
        return $this->items(fn (Builder $scan) => $scan->where('registration_id', $registration->id))->orderBy('given_at')->orderBy('id')->get();
    }

    /**
     * The kinds a free registration may still get: it keeps how many of each, not who eats what.
     * The total is a limit too: someone who ate a veg meal and then changed to non-veg gets no second one.
     *
     * @return array<string, int> kind => how many, those left only
     */
    public function left(EventRegistration $registration): array
    {
        $booked = $registration->meals();
        $given = $this->given($registration)->countBy('meal');
        if ($given->sum() >= array_sum($booked)) {
            return [];
        }
        $kinds = [];
        foreach ($booked as $kind => $quantity) {
            $kinds[$kind] = max(0, $quantity - ($given[$kind] ?? 0));
        }

        return array_filter($kinds);
    }

    /**
     * The pass's rows, those without their food first: a person with their meal, or, where the
     * pass doesn't say who eats what, a meal.
     *
     * @return list<array<string, mixed>>
     */
    public function people(EventRegistration $registration): array
    {
        $given = $this->given($registration);
        $rows = [];
        if ($registration->hasPeople()) {
            foreach (PassPeople::of($registration) as $i => $person) {
                $rows[] = $this->row(['person' => $i], $person['name'], $person['detail'], $person['meal'], $given->firstWhere('person', $i));
            }

            return PassPeople::sorted($rows);
        }
        foreach ($given as $item) {
            $rows[] = $this->row([], '', '', null, $item);
        }
        foreach ($this->left($registration) as $kind => $n) {
            array_push($rows, ...array_fill(0, $n, $this->row(['meal' => (string) $kind], '', '', (string) $kind, null)));
        }

        return PassPeople::sorted($rows);
    }

    /** @return array<string, mixed> */
    private function row(array $send, string $name, string $detail, ?string $meal, ?EventMealServingItem $item): array
    {
        $meal = $item?->meal ?? $meal;

        return [
            // What the slide sends; null: nothing to give.
            'send' => $item || ! $meal ? null : $send,
            'name' => $name,
            'detail' => $detail,
            'meal' => $meal ? ['label' => EventRegistration::mealLabel($meal), 'mark' => EventMeals::mark($meal)] : null,
            'done' => $item ? PassPeople::done('Given', $item->given_at) : null,
            // For Undo.
            'uid' => $item?->uid,
            'none' => $meal ? null : 'No meal',
        ];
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
        $given = $this->items(fn (Builder $scan) => $scan->whereHas('registration', fn (Builder $q) => $q->where('event_id', $event->id)))
            ->groupBy('meal')->selectRaw('meal, count(*) as total')->pluck('total', 'meal')->map(fn ($n) => (int) $n)->all();

        return array_map(fn (string $kind) => [
            'meal' => $kind,
            'label' => EventRegistration::mealLabel($kind),
            'given' => $given[$kind] ?? 0,
            'booked' => $booked[$kind] ?? 0,
        ], array_map('strval', array_keys(EventMeals::kinds() + $booked + $given)));
    }

    /** Meals given and not undone. @param callable(Builder): mixed $of which scans */
    private function items(callable $of): Builder
    {
        return EventMealServingItem::query()
            ->where('status', MasterList::id(EventMealServing::STATUS_LIST, EventMealServing::GIVEN))
            ->whereHas('serving', fn (Builder $scan) => $of($scan));
    }
}
