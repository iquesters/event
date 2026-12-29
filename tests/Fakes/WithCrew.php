<?php

namespace Iquesters\Event\Tests\Fakes;

use Illuminate\Testing\TestResponse;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewDuty;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCrewRules;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/** An organisation with its admin, and crew at its events: what the crew's tests start from. */
trait WithCrew
{
    private Organisation $club;

    private $admin;

    private function startWithCrew(): void
    {
        $this->seed(EventSeeder::class);
        FakeAccounts::register();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    /** Someone in the crew, with these duties: a user of no organisation unless given. */
    private function crew(Event $event, array $duties, $user = null)
    {
        $user ??= $this->makeUser('user');
        $member = EventCrewMember::create(['uid' => Uid::make(), 'event_id' => $event->id, 'user_id' => $user->id, 'status' => EventCrewMember::ACTIVE]);
        foreach ($duties as $duty) {
            EventCrewDuty::create(['crew_member_id' => $member->id, 'duty' => $duty, 'status' => EventCrewMember::ACTIVE]);
        }

        return $user;
    }

    private function add(Event $event, array $data = []): TestResponse
    {
        return $this->postJson(self::FOUNDATION.'/business-entity/store/'.EventCrewRules::CREW.'?event='.$event->uid,
            $data + ['contact' => 'ravi@example.test', 'name' => 'Ravi Kumar', 'duties' => ['check_in', 'food']]);
    }

    private function registered(Event $event, array $attributes = [], array $meals = []): EventRegistration
    {
        $registration = $event->registrations()->create($attributes + ['user_id' => $this->makeUser()->id, 'name' => 'Asha Rao', 'status' => EventRegistration::STATUS_REGISTERED]);
        $registration->saveMeals($meals);

        return $registration;
    }
}
