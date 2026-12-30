<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewDuty;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * An event's admin adds, changes or removes crew: the business entity event-crew
 * (POST business-entity/store/event-crew?event={uid}; PUT, DELETE …/{crew member}). The person is
 * named by email or mobile; someone without an account gets one that is not verified (foundation
 * Support\Accounts). All in one transaction: refused, no account is left behind.
 */
class EventCrewRules implements RecordRules
{
    use Loggable;

    /** The business entity (database/business-entities). */
    public const CREW = 'event-crew';

    /** Meta of a crew member: the admin typed their mobile, not their email. */
    public const BY_MOBILE = 'added_by_mobile';

    private ?Event $event = null;

    private ?EventCrewMember $member = null;

    /** The address the admin typed. */
    private string $contact = '';

    /** @var list<string> the duties before, and now */
    private array $before = [];

    private array $duties = [];

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        if ($action === 'create') {
            $this->event = is_string($input['event'] ?? null) ? Event::query()->where('uid', $input['event'])->first() : null;
        } else {
            $this->member = EventCrewMember::query()->with(['event', 'duties'])->where('uid', (string) $uid)->first();
            $this->event = $this->member?->event;
        }

        return $this->event && EventAccess::canManageEvent($user, $this->event) && ($action !== 'create' || Accounts::available());
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        // One change of this event's crew at a time: the limit and "already in the crew" are counted under it.
        Event::query()->whereKey($this->event->id)->lockForUpdate()->first();
        if ($action === 'delete') {
            return [];
        }

        $input['duties'] = array_values(array_filter((array) ($input['duties'] ?? []), fn ($duty) => $duty !== '' && $duty !== null));
        $offered = array_keys(EventCrew::offered($this->event));
        $data = Validator::validate($input, [
            'duties' => ['required', 'array'],
            'duties.*' => ['string', 'distinct', Rule::in($offered)],
        ] + ($action === 'create' ? [
            'contact' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:120'],
        ] : []), ['duties.required' => 'Tick at least one.'], ['contact' => 'email or WhatsApp number']);
        $this->duties = array_values(array_intersect($offered, $data['duties']));

        return $action === 'create' ? $this->added($data) : $this->changed($offered);
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $said = match ($action) {
            'create' => ['event.crew_added', ['duties' => implode(', ', $this->duties)]],
            'delete' => ['event.crew_removed', []],
            default => ['event.crew_changed', EventActivity::changes(['duties' => [implode(', ', $this->before), implode(', ', $this->duties)]])],
        };
        $history->say($said[0], ['event_crew_members', (string) $record->uid], ['event' => $this->event->uid] + $said[1], (int) $this->event->organisation_id);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Event crew '.['create' => 'added', 'update' => 'changed', 'delete' => 'removed'][$action], ['event' => $this->event->uid, 'member' => $record->uid, 'by' => auth()->id()]);
        if ($action === 'delete') {
            return new RecordAnswer(['uid' => $record->uid], 'Removed from the crew.');
        }
        $member = EventCrewMember::query()->with(['event', 'user', 'duties', 'metas'])->where('uid', $record->uid)->firstOrFail();
        if ($action === 'update') {
            return new RecordAnswer(self::row($member), 'Saved.');
        }
        if (! self::isEmail($this->contact)) {
            $member->setMeta(self::BY_MOBILE, true);
        }
        Hook::fire('event.crew.added', $member, ['contact' => $this->contact]);

        return new RecordAnswer(self::row($member), 'Added. '.(self::isEmail($this->contact)
            ? "We're sending the invitation."
            : 'If your WhatsApp messages are off, send the link yourself.'));
    }

    /**
     * A row of the event's Crew list, also its form's values. The address is partly hidden, and of
     * the kind the admin typed: the account may have an email they never knew.
     *
     * @return array<string, mixed>
     */
    public static function row(EventCrewMember $member): array
    {
        $duties = $member->duties->pluck('duty')->all();
        $mobile = $member->getMeta(self::BY_MOBILE) ? $member->user?->phone : null;

        return [
            'uid' => $member->uid,
            'name' => $member->user?->name ?: 'Crew',
            'address' => Accounts::maskedAddress($mobile ? (object) ['email' => null, 'phone' => $mobile] : $member->user),
            'duties' => array_values(array_intersect(array_keys(EventCrew::offered($member->event)), $duties)),
            'duties_label' => EventCrew::inWords($duties),
            'signed_in_label' => Accounts::isVerified($member->user) ? null : 'Has not signed in yet',
        ];
    }

    /** Is what the admin typed an email (else a mobile number)? */
    public static function isEmail(string $contact): bool
    {
        return str_contains($contact, '@');
    }

    private function added(array $data): array
    {
        $this->contact = trim($data['contact']);
        try {
            $user = Accounts::invite($this->contact, trim($data['name']));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['contact' => $e->getMessage()]);
        }
        $crew = EventCrewMember::query()->where('event_id', $this->event->id);
        if ((clone $crew)->where('user_id', $user->getKey())->exists()) {
            throw ValidationException::withMessages(['contact' => ($user->name ?: 'This person').' is already in the crew.']);
        }
        $most = (int) ConfProvider::from(Module::EVENT)->crew_per_event_max;
        if ($crew->count() >= $most) {
            throw new RecordRefused("This event has its {$most} crew.", 'full');
        }

        return [
            'member__event_id' => $this->event->id,
            'member__user_id' => (int) $user->getKey(),
            'member__status' => EventCrewMember::ACTIVE,
            'duties' => array_map(self::duty(...), $this->duties),
        ];
    }

    /** @param list<string> $offered */
    private function changed(array $offered): array
    {
        $had = EventCrewDuty::query()->where('crew_member_id', $this->member->id)->get()->keyBy('duty');
        $this->before = $had->keys()->all();
        // One whose feature is off now isn't on the form: it stays, for when the feature is on again.
        $this->duties = [...$this->duties, ...array_values(array_diff($this->before, $offered))];

        return ['duties' => array_map(fn (string $duty) => $had->has($duty) ? ['id' => $had[$duty]->id] : self::duty($duty), $this->duties)];
    }

    private static function duty(string $duty): array
    {
        return ['duty' => $duty, 'status' => EventCrewMember::ACTIVE];
    }
}
