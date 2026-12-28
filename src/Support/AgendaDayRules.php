<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\EventDay;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Support\LocalTime;

/**
 * An organiser changes a day of an event: its name, hours and limit (PUT entity/update/event_days/{uid}).
 * The days themselves are made from the event's dates (EventSchedule::syncDays()).
 */
class AgendaDayRules extends AgendaPageRules
{
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        return $action === 'update' && $this->manages($user, EventDay::query()->where('uid', (string) $uid)->first()?->event);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $data = Validator::validate($input, [
            'label' => ['required', 'string', 'max:80'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'capacity' => ['nullable', 'integer', 'min:1'],
        ]);
        $starts = LocalTime::fromInput($data['starts_at'] ?? null);
        $ends = LocalTime::fromInput($data['ends_at'] ?? null);
        if ($starts && $ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'The day must close after it opens.']);
        }
        $values = [
            'label' => trim((string) $data['label']),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'capacity' => filled($data['capacity'] ?? null) ? (int) $data['capacity'] : null,
        ];
        $day = EventDay::query()->where('uid', $uid)->lockForUpdate()->first() ?? throw new \RuntimeException('Record not found');
        $this->compare($day, $values, ['label', 'starts_at', 'ends_at', 'capacity']);

        return $values;
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $this->sayChanged($history, 'day_changed', $record, 'event_days');
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Day changed', ['event' => $this->event->uid, 'day' => $record->uid, 'by' => auth()->id()]);

        return new RecordAnswer($this->schedule->dayRow(EventDay::query()->findOrFail($record->id), $this->event, $this->schedule->dayCounts($this->event), $this->schedule->dayAttendance($this->event)), 'Day saved.');
    }
}
