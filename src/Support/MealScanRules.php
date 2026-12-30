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
 * A pass scanned (or its code typed) at the food counter: one row of event_meal_servings, through
 * the entity API. Nobody has food yet; each person's is saved by MealServingRules.
 *   POST entity/store/event_meal_servings?event={uid}  {code}
 */
class MealScanRules extends MealRules
{
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $action === 'create' && $this->serves($user, is_string($input['event'] ?? null) ? Event::query()->where('uid', $input['event'])->first() : null);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $code = Validator::validate($input, ['code' => ['required', 'string', 'max:500']])['code'];
        $found = TicketCode::find($this->event, $code);
        if (! $found instanceof EventRegistration) {
            throw new RecordRefused(TicketCode::why($found, $code), $found);
        }
        $this->registration = $found;
        $this->confirmedOrRefuse();
        $people = $this->meals->people($found);
        if (array_filter($people, fn (array $row) => ! $row['none']) === []) {
            throw new RecordRefused(EventWords::t('No meal on this pass.'), 'no_meal');
        }
        // The page still shows who got it, and when.
        if (array_filter($people, fn (array $row) => $row['send'] !== null) === []) {
            throw new RecordRefused(EventWords::t('All the food on this pass is given.'), 'already', $this->pass());
        }

        return ['registration_id' => $found->id, 'status' => EventMealServing::SCANNED];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $this->say($history, 'food_scanned', 'event_meal_servings', $record);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Pass scanned for food', ['event' => $this->event->uid, 'registration' => $this->registration->uid, 'by' => auth()->id()]);

        return new RecordAnswer($this->pass(EventMealServing::query()->where('uid', $record->uid)->first()), 'Scanned.');
    }
}
