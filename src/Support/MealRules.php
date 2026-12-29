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
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;

/** What the food counter's saves share: the scan and Undo (MealScanRules), and Food given (MealServingRules). */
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

    /** The scan's event (allows() of an update). */
    protected function eventOf(?string $uid): ?Event
    {
        $this->serving = EventMealServing::query()->with('registration.event')->where('uid', (string) $uid)->first();

        return $this->serving?->registration?->event;
    }

    /** One save for a pass at a time: its registration is locked, then the scan is read again. */
    protected function hold(): void
    {
        $this->registration = EventRegistration::query()->whereKey($this->serving->registration_id)->lockForUpdate()->firstOrFail()->setRelation('event', $this->event);
        $this->serving = EventMealServing::query()->with('items')->whereKey($this->serving->id)->firstOrFail();
    }

    /**
     * What this pass may still get; refused when that is nothing.
     *
     * @return array{kinds: array<string, int>, total: int}
     */
    protected function leftOrRefuse(): array
    {
        if ($why = TicketCode::notConfirmed($this->registration)) {
            throw new RecordRefused($why, 'not_confirmed');
        }
        if ($this->registration->meals() === []) {
            throw new RecordRefused(EventWords::t('No meal on this pass.'), 'no_meal', $this->who());
        }
        $left = $this->meals->left($this->registration);
        if ($left['total'] === 0) {
            $at = LocalTime::at($this->meals->givenAt($this->registration));
            throw new RecordRefused('Already given at '.$at?->format(LocalTime::style($at->isToday() ? 'time' : 'daytime')).'.', 'already', $this->who());
        }

        return $left;
    }

    /** @return array{name: ?string, people: int} */
    protected function who(): array
    {
        return ['name' => $this->registration->displayName(), 'people' => 1 + (int) $this->registration->guests];
    }

    protected function say(RecordHistory $history, string $action, object $record, array $details = []): void
    {
        $history->say('event.'.$action, ['event_meal_servings', (string) $record->uid], ['event' => $this->event->uid] + $details, (int) $this->event->organisation_id);
    }
}
