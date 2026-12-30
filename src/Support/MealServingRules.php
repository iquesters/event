<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventMealServingItem;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;

/**
 * One person's food given after the scan, or that undone (only the event's admins): one row of
 * event_meal_serving_items, through the entity API:
 *   POST entity/store/event_meal_serving_items?scan={scan}  {person: 1}, or {meal: "veg"} where the pass doesn't say who eats what
 *   PUT  entity/update/event_meal_serving_items/{uid}       {undo: true}
 * Counted again under a lock, so two counters, or a double slide, never give one meal twice.
 */
class MealServingRules extends MealRules
{
    private ?EventMealServingItem $item = null;

    /** Who got it, or what. */
    private string $to = '';

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        if ($action === 'create') {
            $this->serving = is_string($input['scan'] ?? null) ? EventMealServing::query()->where('uid', $input['scan'])->first() : null;
        } elseif ($action === 'update' && ! empty($input['undo'])) {
            $this->item = EventMealServingItem::query()->where('uid', (string) $uid)->first();
            $this->serving = $this->item?->serving;
        }

        // Not crew: at the counter what was given stays given.
        return $this->serving && $this->serves($user, $this->serving->registration?->event) && ($action === 'create' || EventAccess::canManageEvent($user, $this->event));
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        // One save for a pass at a time.
        $this->registration = EventRegistration::query()->whereKey($this->serving->registration_id)->lockForUpdate()->firstOrFail()->setRelation('event', $this->event);
        if ($action === 'update') {
            $this->item->refresh();
            $this->to = $this->item->person === null ? EventRegistration::mealLabel($this->item->meal) : PassPeople::of($this->registration)[$this->item->person]['name'] ?? '';
            if ($this->item->status !== EventMealServing::GIVEN) {
                throw new RecordRefused('This is undone already.', 'not_given', $this->pass($this->serving));
            }

            return ['status' => EventMealServing::UNDONE];
        }

        $this->confirmedOrRefuse();
        [$person, $meal] = $this->registration->hasPeople() ? $this->forPerson($input) : $this->ofKind($input);

        return ['meal_serving_id' => $this->serving->id, 'person' => $person, 'meal' => $meal, 'status' => EventMealServing::GIVEN, 'given_at' => now(), 'given_by' => (int) auth()->id()];
    }

    /** @return array{0: int, 1: string} */
    private function forPerson(array $input): array
    {
        $i = (int) Validator::validate($input, ['person' => ['required', 'integer', 'min:0', 'max:'.(int) $this->registration->guests]])['person'];
        $this->to = PassPeople::of($this->registration)[$i]['name'];
        if ($this->meals->given($this->registration)->contains('person', $i)) {
            // Another counter was quicker: the page shows it as it is now.
            throw new RecordRefused($this->to.' has their food already.', 'already', $this->pass($this->serving));
        }
        if (! $meal = PassPeople::of($this->registration)[$i]['meal']) {
            throw new RecordRefused('No meal for '.$this->to.'.', 'no_meal', $this->pass($this->serving));
        }

        return [$i, (string) $meal];
    }

    /** @return array{0: null, 1: string} */
    private function ofKind(array $input): array
    {
        $meal = Validator::validate($input, ['meal' => ['required', 'string', 'max:191']])['meal'];
        $this->to = EventRegistration::mealLabel($meal);
        if (! isset($this->meals->left($this->registration)[$meal])) {
            throw new RecordRefused(EventWords::t('No '.$this->to.' left on this pass.'), 'already', $this->pass($this->serving));
        }

        return [null, $meal];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $this->say($history, $action === 'create' ? 'food_given' : 'food_undone', 'event_meal_serving_items', $record);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo($action === 'create' ? 'Food given' : 'Food undone', ['event' => $this->event->uid, 'registration' => $this->registration->uid, 'by' => auth()->id()]);

        return new RecordAnswer($this->pass($this->serving), ($action === 'create' ? 'Food given: ' : 'Undone: ').$this->to.'.');
    }
}
