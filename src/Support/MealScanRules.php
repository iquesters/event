<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;

/**
 * A pass scanned (or its code typed) at the food counter, and Undo of food that was given: one row
 * of event_meal_servings, through the entity API:
 *   POST entity/store/event_meal_servings?event={uid}  {code}
 *   PUT  entity/update/event_meal_servings/{uid}       {undo: true}
 */
class MealScanRules extends MealRules
{
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return match ($action) {
            'create' => $this->serves($user, is_string($input['event'] ?? null) ? Event::query()->where('uid', $input['event'])->first() : null),
            'update' => ! empty($input['undo']) && $this->serves($user, $this->eventOf($uid)),
            default => false,
        };
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        if ($action === 'update') {
            $this->hold();
            if ($this->serving->status !== EventMealServing::GIVEN) {
                throw new RecordRefused('This is undone already.', 'not_given');
            }

            return ['status' => EventMealServing::UNDONE];
        }

        $found = TicketCode::find($this->event, Validator::validate($input, ['code' => ['required', 'string', 'max:500']])['code']);
        if (! $found instanceof EventRegistration) {
            throw new RecordRefused(TicketCode::why($found), $found);
        }
        $this->registration = $found;
        $this->leftOrRefuse();

        return ['registration_id' => $found->id, 'status' => EventMealServing::SCANNED];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $action === 'create'
            ? $this->say($history, 'food_scanned', $record)
            : $this->say($history, 'food_undone', $record, ['meals' => (int) $this->serving->items->sum('quantity')]);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo($action === 'create' ? 'Pass scanned for food' : 'Food undone', ['event' => $this->event->uid, 'registration' => $this->registration->uid, 'by' => auth()->id()]);
        $answer = ['uid' => $record->uid] + $this->who() + ['totals' => $this->meals->totals($this->event)];
        if ($action === 'update') {
            return new RecordAnswer($answer, 'Undone for '.$this->registration->displayName().'.');
        }
        $left = $this->meals->left($this->registration);

        return new RecordAnswer($answer + [
            'left' => $left['total'],
            'kinds' => array_map(fn (string $kind) => ['meal' => $kind, 'label' => EventRegistration::mealLabel($kind), 'left' => $left['kinds'][$kind]], array_map('strval', array_keys($left['kinds']))),
            'note' => $this->registration->checked_in_at ? null : 'Not checked in yet.',
        ], 'Scanned.');
    }
}
