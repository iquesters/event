<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventAgendaSessionReservation;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Event\Models\EventCrewDuty;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\Uid;

/** Events' part in deleting an account and merging two (foundation AccountLifecycle). */
class AccountDataTest extends TestCase
{
    private function registration(Event $event, int $userId, array $attributes = []): EventRegistration
    {
        $values = $attributes + [
            'event_id' => $event->id,
            'user_id' => $userId,
            'name' => 'Asha Roy',
            'email' => 'asha@example.test',
            'phone' => '+919800000001',
            'status' => EventRegistration::STATUS_REGISTERED,
            'note' => 'Window seat please',
            'people' => [
                ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'phone' => '+919800000001', 'role' => 'registrant', 'meal' => 'veg', 'member_details' => ['batch' => '2004']],
                ['name' => 'Ravi Roy', 'email' => null, 'phone' => null, 'role' => 'guest', 'meal' => 'non_veg', 'relation' => 'spouse'],
            ],
        ];
        $registration = EventRegistration::create(array_diff_key($values, ['people' => 1]));
        $registration->savePeople($values['people']);

        return $registration;
    }

    private function order(Event $event, int $userId, string $status, float $total): Order
    {
        return Order::create([
            'organisation_id' => $event->organisation_id,
            'reference' => 'T-'.mt_rand(1000, 9999),
            'user_id' => $userId,
            'status' => $status,
            'subtotal' => $total,
            'total' => $total,
        ]);
    }

    public function test_an_upcoming_paid_registration_or_a_payment_being_checked_holds_the_deletion_up(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $paidEvent = $this->makeEvent($organisation, ['title' => 'Reunion Dinner']);
        $checkedEvent = $this->makeEvent($organisation, ['title' => 'Sports Day']);
        $freeEvent = $this->makeEvent($organisation, ['title' => 'Open Mic']);
        $pastEvent = $this->makeEvent($organisation, ['title' => 'Last Year', 'starts_at' => now()->subYear(), 'ends_at' => now()->subYear()->addHours(3)]);

        $this->registration($paidEvent, $user->id, ['order_id' => $this->order($paidEvent, $user->id, Order::STATUS_PAID, 1500)->id]);
        $this->registration($checkedEvent, $user->id, ['status' => EventRegistration::STATUS_UNDER_REVIEW, 'order_id' => $this->order($checkedEvent, $user->id, Order::STATUS_UNDER_REVIEW, 500)->id]);
        $this->registration($freeEvent, $user->id);
        $this->registration($pastEvent, $user->id, ['order_id' => $this->order($pastEvent, $user->id, Order::STATUS_PAID, 900)->id]);

        $blockers = AccountLifecycle::blockersFor($user->id);
        $text = implode(' | ', $blockers);
        $this->assertStringContainsString('Your paid registration for "Reunion Dinner"', $text);
        $this->assertStringContainsString('Your payment for "Sports Day"', $text);
        // A free one and one already over don't.
        $this->assertStringNotContainsString('Open Mic', $text);
        $this->assertStringNotContainsString('Last Year', $text);
        // The order being checked is commerce's too (said once each).
        $this->assertStringContainsString('is being checked', $text);
    }

    public function test_erasing_keeps_registrations_as_deleted_user_and_cancels_the_upcoming_ones(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $upcoming = $this->registration($this->makeEvent($organisation), $user->id);
        $pastEvent = $this->makeEvent($organisation, ['title' => 'Last Year', 'starts_at' => now()->subYear(), 'ends_at' => now()->subYear()->addHours(3)]);
        $past = $this->registration($pastEvent, $user->id);
        EventFeedbackResponse::create(['event_id' => $pastEvent->id, 'user_id' => $user->id, 'anonymous' => false]);
        // Also what they typed without signing in.
        $typed = EventFeedbackResponse::create(['event_id' => $pastEvent->id, 'matched_user_id' => $user->id, 'email' => $user->email, 'phone' => '+91 98000 00001']);
        $typed->setMeta(EventFeedbackResponse::IP_ADDRESS, '203.0.113.7');
        // And what was never matched: closed after the first page, or looked up too often.
        $user->forceFill(['phone' => '+919800000044'])->save();
        $unmatched = [
            EventFeedbackResponse::create(['event_id' => $pastEvent->id, 'email' => mb_strtolower($user->email)]),
            EventFeedbackResponse::create(['event_id' => $pastEvent->id, 'email' => 'another@example.test', 'phone' => '+91 98000 00044']),
        ];
        $unmatched[1]->setMeta(EventFeedbackResponse::NAME, 'Asha Roy');
        $someone = EventFeedbackResponse::create(['event_id' => $pastEvent->id, 'email' => 'mira@example.test', 'phone' => '+91 98000 00045']);
        // Another account's with the same mobile (a family's) is theirs.
        $brother = $this->makeUser();
        $shared = EventFeedbackResponse::create(['event_id' => $pastEvent->id, 'matched_user_id' => $brother->id, 'email' => 'arun@example.test', 'phone' => '+91 98000 00044']);
        $shared->setMeta(EventFeedbackResponse::NAME, 'Arun Roy');
        $other = $this->registration($pastEvent, $this->makeUser()->id, ['name' => 'Mira Sen']);

        AccountLifecycle::erase($user->id);

        $upcoming->refresh();
        $past->refresh();
        $this->assertSame(EventRegistration::STATUS_CANCELLED, $upcoming->status);
        $this->assertSame(EventRegistration::STATUS_REGISTERED, $past->status, 'one already over stays as it was');
        $this->assertSame('Deleted user', $past->name);
        $this->assertNull($past->email);
        $this->assertNull($past->phone);
        $this->assertNull($past->note);
        $this->assertSame(['Deleted user', 'Guest'], array_column($past->peopleList(), 'name'));
        $this->assertSame([[], []], array_column($past->peopleList(), 'member_details'));
        $this->assertSame(['veg', 'non_veg'], array_column($past->peopleList(), 'meal'), 'counts stay');
        $this->assertTrue(EventFeedbackResponse::query()->where('user_id', $user->id)->value('anonymous'));
        $typed = $typed->fresh();
        $this->assertSame([true, null, null, null, 0], [$typed->anonymous, $typed->email, $typed->phone, $typed->matched_user_id, $typed->metas()->count()]);
        foreach ($unmatched as $response) {
            $response = $response->fresh();
            $this->assertSame([true, null, null, 0], [$response->anonymous, $response->email, $response->phone, $response->metas()->count()]);
        }
        $this->assertSame('mira@example.test', $someone->fresh()->email);
        $shared = $shared->fresh();
        $this->assertSame([false, 'arun@example.test', null, $brother->id, 1], [$shared->anonymous, $shared->email, $shared->phone, (int) $shared->matched_user_id, $shared->metas()->count()]);
        $this->assertSame('Mira Sen', $other->fresh()->name);
    }

    public function test_erasing_gives_back_the_places_reserved_at_sessions(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $session = EventAgendaSession::create(['event_id' => $event->id, 'title' => 'Workshop', 'starts_at' => $event->starts_at, 'capacity' => 20]);
        $user = $this->makeUser();
        $mine = $this->registration($event, $user->id);
        $theirs = $this->registration($event, $this->makeUser()->id, ['name' => 'Mira Sen']);
        EventAgendaSessionReservation::create(['session_id' => $session->id, 'registration_id' => $mine->id, 'seats' => 3]);
        EventAgendaSessionReservation::create(['session_id' => $session->id, 'registration_id' => $theirs->id, 'seats' => 2]);
        $this->assertSame(5, app(EventSchedule::class)->reservedSeats($session));

        AccountLifecycle::erase($user->id);

        // Only the other person's places stay reserved.
        $this->assertSame(EventRegistration::STATUS_CANCELLED, $mine->fresh()->status);
        $this->assertSame(2, app(EventSchedule::class)->reservedSeats($session));
    }

    public function test_merging_moves_registrations_and_keeps_both_when_both_were_in_one_event(): void
    {
        $organisation = $this->makeOrganisation();
        $kept = $this->makeUser();
        $other = $this->makeUser();
        $shared = $this->makeEvent($organisation, ['title' => 'Reunion Dinner']);
        $onlyOther = $this->makeEvent($organisation, ['title' => 'Sports Day']);
        $keptRegistration = $this->registration($shared, $kept->id, ['note' => null]);
        $otherShared = $this->registration($shared, $other->id, ['note' => null]);
        $otherOnly = $this->registration($onlyOther, $other->id);
        $click = EventBookingVisit::create(['event_id' => $onlyOther->id, 'organisation_id' => $organisation->id, 'kind' => 'forward', 'place' => 'page', 'device' => 'phone', 'booking_host' => 'tickets.example.com', 'visitor' => str_repeat('a', 32), 'user_id' => $other->id, 'visited_at' => now()]);

        $notes = AccountLifecycle::move($other->id, $kept->id);

        $this->assertSame($kept->id, $click->fresh()->user_id);
        $this->assertSame($kept->id, (int) $otherOnly->fresh()->user_id);
        // Both kept (one registration per account and event), marked as the same person.
        $this->assertSame($other->id, (int) $otherShared->fresh()->user_id);
        $this->assertStringContainsString($keptRegistration->uid, $otherShared->fresh()->note);
        $this->assertStringContainsString($otherShared->uid, $keptRegistration->fresh()->note);
        $this->assertSame(['Both accounts were registered for "Reunion Dinner": both registrations are kept, and the organiser can see they are the same person.'], $notes);
    }

    public function test_a_cancelled_event_never_holds_the_deletion_up(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->makeUser();
        $event = $this->makeEvent($organisation, ['title' => 'Reunion Dinner']);
        $this->registration($event, $user->id, ['order_id' => $this->order($event, $user->id, Order::STATUS_PAID, 1500)->id]);
        $this->assertNotSame([], AccountLifecycle::blockersFor($user->id));

        // The organisers called it off: nothing the person could cancel or pay is left.
        $event->update(['status' => Event::STATUS_CANCELLED]);
        $this->assertStringNotContainsString('Reunion Dinner', implode(' | ', AccountLifecycle::blockersFor($user->id)));
    }

    public function test_merging_moves_the_live_registration_when_the_kept_account_had_cancelled(): void
    {
        $organisation = $this->makeOrganisation();
        $kept = $this->makeUser();
        $other = $this->makeUser();
        $event = $this->makeEvent($organisation, ['title' => 'Reunion Dinner']);
        $cancelled = $this->registration($event, $kept->id, ['status' => EventRegistration::STATUS_CANCELLED, 'note' => null]);
        $live = $this->registration($event, $other->id, ['note' => null]);

        $notes = AccountLifecycle::move($other->id, $kept->id);

        // The paid, live one is on the kept account now; the cancelled one stays behind, both marked.
        $this->assertSame($kept->id, (int) $live->fresh()->user_id);
        $this->assertSame($other->id, (int) $cancelled->fresh()->user_id);
        $this->assertStringContainsString($cancelled->uid, $live->fresh()->note);
        $this->assertStringContainsString($live->uid, $cancelled->fresh()->note);
        $this->assertSame([], $notes);
    }

    public function test_what_someone_did_for_another_person_is_not_their_own_data(): void
    {
        // Download my data (foundation PersonalData) lists by "person": here the row belongs to its parent.
        $entities = (new \ReflectionClass(\Iquesters\Event\Database\Seeders\EventSeeder::class))->getDefaultProperties()['entities'];

        $this->assertArrayNotHasKey('person', $entities['event_registration_edits']);
        $this->assertSame('event_registrations', $entities['event_registration_edits']['parent'][0]);
        $this->assertSame('user_id', $entities['event_registrations']['person'] ?? 'user_id');
    }

    /** Someone in the crew of an event, with these duties. */
    private function crew(Event $event, int $userId, array $duties): EventCrewMember
    {
        $member = EventCrewMember::create(['uid' => Uid::make(), 'event_id' => $event->id, 'user_id' => $userId, 'status' => EventCrewMember::ACTIVE]);
        foreach ($duties as $duty) {
            $member->duties()->create(['duty' => $duty, 'status' => EventCrewMember::ACTIVE]);
        }

        return $member;
    }

    public function test_a_deleted_account_is_in_no_crew_any_more_and_what_it_did_stays(): void
    {
        $event = $this->makeEvent($this->makeOrganisation());
        [$gone, $stays] = [$this->makeUser(), $this->makeUser()];
        $this->crew($event, $gone->id, ['food']);
        $this->crew($event, $stays->id, ['food']);
        $serving = EventMealServing::create(['uid' => Uid::make(), 'registration_id' => $this->registration($event, $stays->id)->id, 'status' => EventMealServing::SCANNED, 'created_by' => $gone->id]);
        $food = $serving->items()->create(['uid' => Uid::make(), 'person' => 0, 'meal' => 'veg', 'status' => EventMealServing::GIVEN, 'given_at' => now(), 'given_by' => $gone->id, 'created_by' => $gone->id]);

        AccountLifecycle::erase($gone->id);
        $this->assertSame([$stays->id], EventCrewMember::query()->pluck('user_id')->all());
        $this->assertSame(1, EventCrewDuty::query()->count());
        $this->assertSame([$gone->id, $gone->id], [$food->fresh()->given_by, (int) $serving->fresh()->created_by]);
    }

    public function test_combined_accounts_keep_every_crew_place_with_the_duties_of_both(): void
    {
        $organisation = $this->makeOrganisation();
        [$both, $one] = [$this->makeEvent($organisation), $this->makeEvent($organisation)];
        [$from, $to] = [$this->makeUser(), $this->makeUser()];
        $kept = $this->crew($both, $to->id, ['check_in', 'food']);
        $this->crew($both, $from->id, ['food', 'attendees']);
        $moved = $this->crew($one, $from->id, ['agenda']);

        AccountLifecycle::move($from->id, $to->id);
        $this->assertSame([[$kept->id, $to->id], [$moved->id, $to->id]], EventCrewMember::query()->orderBy('id')->get()->map(fn ($m) => [$m->id, $m->user_id])->all());
        $this->assertEqualsCanonicalizing(['check_in', 'food', 'attendees'], $kept->duties()->pluck('duty')->all());
        $this->assertSame(['agenda'], $moved->duties()->pluck('duty')->all());
    }
}
