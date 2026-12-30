<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\MealCounter;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\System\Traits\Loggable;

/** What the food counter's saves share: the scan (MealScanRules), and each person's food given or undone (MealServingRules). */
abstract class MealRules implements RecordRules
{
    use Loggable;

    protected ?Event $event = null;

    protected ?EventMealServing $serving = null;

    protected ?EventRegistration $registration = null;

    public function __construct(protected readonly MealCounter $meals) {}

    /** An event with food where they do Food; anything else looks missing. */
    protected function serves(?Authenticatable $user, ?Event $event): bool
    {
        $this->event = $event;

        return $event && EventMeals::asked($event) && EventAccess::may($user, $event, EventCrew::FOOD);
    }

    /** Refused when the pass isn't confirmed. */
    protected function confirmedOrRefuse(): void
    {
        if ($why = TicketCode::notConfirmed($this->registration)) {
            throw new RecordRefused($why, 'not_confirmed');
        }
    }

    /**
     * The pass as the page shows it: a row for each person, those without their food first.
     *
     * @return array<string, mixed>
     */
    protected function pass(?EventMealServing $scan = null): array
    {
        $people = PassPeople::count($this->registration);

        return [
            'uid' => $scan?->uid,
            // Where the pass doesn't say who eats what, its rows are meals: here is whose pass it is.
            'title' => $this->registration->hasPeople() ? $people : $this->registration->displayName().', '.$people,
            'short_code' => $this->registration->shortCode(),
            'note' => $this->registration->checked_in_at ? null : 'Not checked in yet.',
            'people' => $this->meals->people($this->registration),
            'totals' => $this->meals->totals($this->event),
        ];
    }

    protected function say(RecordHistory $history, string $action, string $table, object $record): void
    {
        $history->say('event.'.$action, [$table, (string) $record->uid], ['event' => $this->event->uid], (int) $this->event->organisation_id);
    }
}
