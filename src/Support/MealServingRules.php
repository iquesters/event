<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;

/**
 * "Food given" at the food counter, after the scan: the business entity event-meal-serving
 * (PUT business-entity/update/event-meal-serving/{scan}  {meals: {veg: 2, non_veg: 1}}). Counted
 * again under a lock, so two counters, or a double tap, never give one meal twice.
 */
class MealServingRules extends MealRules
{
    /** The business entity (database/business-entities). */
    public const SERVING = 'event-meal-serving';

    /** @var array<string, int> */
    private array $given = [];

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $action === 'update' && $this->serves($user, $this->eventOf($uid));
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $meals = Validator::validate($input, ['meals' => ['required', 'array'], 'meals.*' => ['integer', 'min:0', 'max:1000']])['meals'];
        $this->given = array_filter(array_map('intval', $meals));
        $this->hold();
        if ($this->serving->status === EventMealServing::UNDONE) {
            throw new RecordRefused('This was undone: scan the pass again.', 'undone');
        }
        $left = $this->leftOrRefuse();
        if ($this->serving->status === EventMealServing::GIVEN) {
            throw new RecordRefused('This food is given already: scan the pass again for the rest.', 'given');
        }
        if ($this->given === []) {
            throw ValidationException::withMessages(['meals' => 'Choose at least one meal.']);
        }
        foreach ($this->given as $kind => $quantity) {
            if ($quantity > ($left['kinds'][$kind] ?? 0)) {
                throw new RecordRefused('Only '.($left['kinds'][$kind] ?? 0).' '.EventRegistration::mealLabel((string) $kind).' left on this pass.', 'too_many');
            }
        }
        if (array_sum($this->given) > $left['total']) {
            throw new RecordRefused("Only {$left['total']} left on this pass.", 'too_many');
        }

        return [
            'serving__status' => EventMealServing::GIVEN,
            'serving__given_at' => now(),
            'serving__given_by' => (int) auth()->id(),
            'items' => array_map(fn (string $kind) => ['meal' => $kind, 'quantity' => $this->given[$kind]], array_map('strval', array_keys($this->given))),
        ];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $this->say($history, 'food_given', $record, ['meals' => array_sum($this->given)]);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Food given', ['event' => $this->event->uid, 'registration' => $this->registration->uid, 'meals' => array_sum($this->given), 'by' => auth()->id()]);

        return new RecordAnswer(['uid' => $record->uid] + $this->who() + ['totals' => $this->meals->totals($this->event)],
            'Food given to '.$this->registration->displayName().': '.EventMeals::countsInWords($this->given).'.');
    }
}
