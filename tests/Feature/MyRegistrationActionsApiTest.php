<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\FeedbackPresets;
use Iquesters\Event\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** The registrant's own actions from an app: cancel, change who comes, correct details, feedback. */
class MyRegistrationActionsApiTest extends TestCase
{
    private const API = '/api/event/v1/me/events/';

    private const PERSON = ['name' => 'Rahul Sen', 'email' => 'rahul@example.test', 'phone_code' => '+91', 'phone' => '9800000001', 'gender' => 'male', 'meal' => 'veg'];

    private const GUEST = ['name' => 'Asha Sen', 'relation' => 'spouse', 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg'];

    private function paidEvent(): Event
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'))->postJson('/events/manage', [
            'organisation_id' => $organisation->id,
            'title' => 'Alumni Meet',
            'starts_at' => now()->addMonth()->setTime(10, 0)->format('Y-m-d\TH:i'),
            'status' => 'published',
            'visibility' => 'public',
            'venue' => 'School auditorium',
            'registration_open' => true,
            'is_paid' => true,
            'tickets' => [['name' => 'Guest pass', 'price' => 600, 'for' => 'adults']],
        ])->assertCreated();
        auth()->forgetGuards();

        return Event::query()->latest('id')->firstOrFail();
    }

    public function test_a_free_registration_is_cancelled_from_the_app(): void
    {
        $event = $this->makeEvent($this->makeOrganisation(), ['visibility' => 'public', 'registration_open' => true, 'starts_at' => now()->addWeek()]);
        Sanctum::actingAs($this->makeUser());
        $uid = $this->postJson(self::API.$event->uid.'/register', ['guests' => 1])->assertOk()->json('response_schema.data.uid');

        $this->getJson('/api/event/v1/me/registrations/'.$uid)->assertOk()
            ->assertJsonPath('response_schema.data.actions.may_cancel', true)
            ->assertJsonPath('response_schema.data.actions.may_change', false)
            ->assertJsonPath('response_schema.data.actions.feedback.open', false);

        $this->postJson(self::API.$event->uid.'/cancel')->assertOk()->assertJsonPath('response_schema.data.status', 'cancelled');
        $this->assertSame(EventRegistration::STATUS_CANCELLED, EventRegistration::query()->where('uid', $uid)->value('status'));
        $this->postJson(self::API.$event->uid.'/cancel')->assertNotFound();
    }

    public function test_a_paid_registration_changes_who_comes_corrects_details_and_cancels(): void
    {
        $event = $this->paidEvent();
        Sanctum::actingAs($this->makeUser());
        $data = $this->postJson(self::API.$event->uid.'/register', self::PERSON + ['guests' => [], 'accept_terms' => true])->assertOk()->json('response_schema.data');

        $this->getJson('/api/event/v1/me/registrations/'.$data['uid'])
            ->assertJsonPath('response_schema.data.actions.may_change', true)
            ->assertJsonPath('response_schema.data.actions.may_edit', true);

        // Change: the form (no terms again) filled in; adding a guest makes it ₹1200 on the same order.
        $form = $this->getJson(self::API.$event->uid.'/change')->assertOk()->json('response_schema.data');
        $this->assertNotContains('accept_terms', array_column($form['form']['fields'], 'id'));
        $this->assertSame('Rahul Sen', $form['values']['name']);
        $this->postJson(self::API.$event->uid.'/change', self::PERSON + ['guests' => [self::GUEST]])->assertOk()
            ->assertJsonPath('response_schema.data.order_uid', $data['order_uid'])
            ->assertJsonPath('response_schema.data.message', 'Changes saved: the total is now ₹1,200.00.');
        $this->assertSame(1, (int) EventRegistration::query()->where('uid', $data['uid'])->value('guests'));

        // Details: a guest's name corrected (no adding people here).
        $details = $this->getJson(self::API.$event->uid.'/details')->assertOk()->json('response_schema.data');
        $values = $details['values'];
        $values['guests'][0]['name'] = 'Asha R. Sen';
        $this->putJson(self::API.$event->uid.'/details', $values)->assertOk();
        $this->assertSame('Asha R. Sen', EventRegistration::query()->where('uid', $data['uid'])->first()->peopleList()[1]['name']);
        $values['guests'][] = self::GUEST;
        $this->putJson(self::API.$event->uid.'/details', $values)->assertStatus(422)->assertJsonValidationErrors('guests', 'response_schema.errors');

        $this->postJson(self::API.$event->uid.'/cancel')->assertOk();
        $this->assertSame(EventRegistration::STATUS_CANCELLED, EventRegistration::query()->where('uid', $data['uid'])->value('status'));
    }

    public function test_feedback_from_the_app(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation, ['type' => 'Reunion', 'visibility' => 'public', 'starts_at' => now()->subHour(), 'feedback_enabled' => true, 'feedback_anonymous' => true]);
        FeedbackPresets::apply($event);
        $user = $this->makeUser();
        $event->registrations()->create(['user_id' => $user->id, 'status' => 'registered']);
        Sanctum::actingAs($user);

        $form = $this->getJson(self::API.$event->uid.'/feedback')->assertOk()
            ->assertJsonPath('response_schema.data.open', true)->json('response_schema.data.form.fields');
        $answers = [];
        foreach ($form as $field) {
            $answers[$field['id']] = match ($field['type']) {
                'radio' => $field['options'][0]['value'],
                'checkbox' => true,
                default => 'Loved it',
            };
        }
        $first = $form[0]['id'];
        $this->postJson(self::API.$event->uid.'/feedback', [$first => 9] + $answers)->assertStatus(422)->assertJsonValidationErrors($first, 'response_schema.errors');
        $this->postJson(self::API.$event->uid.'/feedback', $answers)->assertOk();
        $this->assertTrue(EventFeedbackResponse::firstOrFail()->isFinished());
        $this->assertNotContains('anonymous', array_column($form, 'id'), 'not asked any more');

        // They may send another; with its form closed nobody can.
        $this->getJson(self::API.$event->uid.'/feedback')->assertJsonPath('response_schema.data.open', true);
        $event->feedbackForms()->sole()->update(['status' => 'closed']);
        $this->getJson(self::API.$event->uid.'/feedback')->assertJsonPath('response_schema.data.open', false)
            ->assertJsonPath('response_schema.data.reason', 'Feedback is not open for this event.');
    }
}
