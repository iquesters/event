<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Services\AgendaBoard;
use Iquesters\Event\Services\AgendaRun;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;

/**
 * An organiser adds a room to an event (POST entity/store/event_rooms?event={uid}), changes or
 * deletes one (entity/update|delete/event_rooms/{uid}). The sessions of a deleted room stay,
 * without a room: the database does that (room_id, nullOnDelete).
 */
class AgendaRoomRules extends AgendaPageRules
{
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        $event = $action === 'create'
            ? $this->named($input)
            : EventRoom::query()->where('uid', (string) $uid)->first()?->event;

        return $this->manages($user, $event);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        if ($action === 'delete') {
            // As a press does, so none is saved meanwhile.
            EventDay::query()->where('event_id', $this->event->id)->lockForUpdate()->get();
            if (AgendaBoard::isWriting($this->event)) {
                throw new RecordRefused(AgendaRun::WAIT, 'wait');
            }

            return [];
        }
        $data = Validator::validate($input, [
            'name' => ['required', 'string', 'max:80'],
            'capacity' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $values = [
            'name' => trim((string) $data['name']),
            'capacity' => filled($data['capacity'] ?? null) ? (int) $data['capacity'] : null,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
        ];
        if ($action === 'create') {
            return $values + ['event_id' => $this->event->id, 'sort' => (int) $this->event->rooms()->max('sort') + 1];
        }
        $room = EventRoom::query()->where('uid', $uid)->lockForUpdate()->first() ?? throw new \RuntimeException('Record not found');
        $this->compare($room, $values, ['name', 'capacity']);

        return $values;
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        match ($action) {
            'create' => $this->say($history, 'room_created', $record, 'event_rooms'),
            'update' => $this->sayChanged($history, 'room_changed', $record, 'event_rooms'),
            'delete' => $this->say($history, 'room_deleted', $record, 'event_rooms'),
        };
    }

    public function saved(string $action, object $record): mixed
    {
        [$log, $message, $data] = match ($action) {
            'create' => ['Room added', "{$record->name} added.", ['uid' => $record->uid, 'redirect_url' => 'reload']],
            'update' => ['Room changed', 'Room saved.', $this->schedule->roomRow(EventRoom::query()->findOrFail($record->id))],
            'delete' => ['Room deleted', 'Room deleted. Its sessions have no room now.', ['uid' => $record->uid]],
        };
        static::logInfo($log, ['event' => $this->event->uid, 'room' => $record->uid, 'by' => auth()->id()]);

        return new RecordAnswer($data, $message);
    }
}
