<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\MealServingRules;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\Activity;

/** The food counter: a pass is scanned, the food given, perhaps undone; one meal for each that was booked. */
class EventFoodTest extends TestCase
{
    use WithCrew;

    private Event $event;

    private $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
        Carbon::setTestNow('2027-01-03 13:04:00');
        $this->event = $this->makeEvent($this->club, ['title' => 'Annual Meet', 'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-04 18:00:00', 'meal_mode' => 'included']);
        $this->ravi = $this->crew($this->event, [EventCrew::FOOD]);
        $this->actingAs($this->ravi);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scan(string $code, ?Event $event = null): TestResponse
    {
        return $this->postJson(self::FOUNDATION.'/entity/store/event_meal_servings?event='.($event ?? $this->event)->uid, ['code' => $code]);
    }

    private function give(string $scan, array $meals): TestResponse
    {
        return $this->putJson(self::FOUNDATION.'/business-entity/update/'.MealServingRules::SERVING.'/'.$scan, ['meals' => $meals]);
    }

    private function undo(string $scan): TestResponse
    {
        return $this->putJson(self::FOUNDATION.'/entity/update/event_meal_servings/'.$scan, ['undo' => true]);
    }

    /** Scan a pass; the scan's uid. */
    private function scanned(EventRegistration $pass): string
    {
        return $this->scan($pass->uid)->assertCreated()->json('response_schema.data.uid');
    }

    private function refused(TestResponse $answer, string $code, string $message): void
    {
        $answer->assertStatus(409)->assertJsonPath('message', $message)->assertJsonPath('response_schema.errors.code', $code);
    }

    public function test_the_scan_and_the_food_given_are_saved_each_with_its_time_and_person(): void
    {
        $pass = $this->registered($this->event, ['guests' => 2], ['veg' => 2, 'non_veg' => 1]);
        $answer = $this->scan($pass->uid)->assertCreated();
        $data = $answer->json('response_schema.data');
        $this->assertSame(['Asha Rao', 3, 3, 'Not checked in yet.'], [$data['name'], $data['people'], $data['left'], $data['note']]);
        $this->assertSame([['meal' => 'veg', 'label' => 'Veg', 'left' => 2], ['meal' => 'non_veg', 'label' => 'Non-veg', 'left' => 1]], $data['kinds']);
        $row = EventMealServing::query()->sole();
        $this->assertSame([$pass->id, 'scanned', '2027-01-03 13:04:00', $this->ravi->id, null, null], [$row->registration_id, $row->status, (string) $row->created_at, (int) $row->created_by, $row->given_at, $row->given_by]);
        $this->assertSame(0, $row->items()->count());

        // The other counter's crew gives it, a minute later.
        Carbon::setTestNow('2027-01-03 13:05:00');
        $meera = $this->crew($this->event, [EventCrew::FOOD]);
        $this->actingAs($meera);
        $this->give($row->uid, ['veg' => 2, 'non_veg' => 0])->assertOk()->assertJsonPath('message', 'Food given to Asha Rao: 2 Veg.')
            ->assertJsonPath('response_schema.data.totals', [['meal' => 'veg', 'label' => 'Veg', 'given' => 2, 'booked' => 2], ['meal' => 'non_veg', 'label' => 'Non-veg', 'given' => 0, 'booked' => 1]]);
        $row = $row->fresh();
        $this->assertSame(['given', '2027-01-03 13:05:00', $meera->id, $this->ravi->id], [$row->status, (string) $row->given_at, $row->given_by, (int) $row->created_by]);
        $this->assertSame([['veg', 2, 'active']], $row->items->map(fn ($i) => [$i->meal, $i->quantity, $i->status])->all());

        // The other guest comes later: only what is left; then nothing is.
        Carbon::setTestNow('2027-01-03 13:20:00');
        $second = $this->scan($pass->uid)->assertCreated()->assertJsonPath('response_schema.data.kinds', [['meal' => 'non_veg', 'label' => 'Non-veg', 'left' => 1]])->json('response_schema.data.uid');
        $this->give($second, ['non_veg' => 1])->assertOk();
        Carbon::setTestNow('2027-01-03 13:30:00');
        $this->refused($this->scan($pass->uid), 'already', 'Already given at 1:20 PM.');
        $this->assertSame(2, EventMealServing::query()->count());
        // One for the whole event, also on its second day.
        Carbon::setTestNow('2027-01-04 13:00:00');
        $this->scan($pass->uid)->assertStatus(409)->assertJsonPath('response_schema.errors.name', 'Asha Rao')->assertJsonPath('response_schema.errors.people', 3);

        // The log: counts, no name.
        $log = Activity::query()->with('metas')->where('action', 'like', 'event.food%')->orderBy('id')->get();
        $this->assertSame(['event.food_scanned', 'event.food_given', 'event.food_scanned', 'event.food_given'], $log->pluck('action')->all());
        $this->assertStringNotContainsString('Asha', $log->toJson());
    }

    public function test_scanned_and_never_given_counts_as_nothing(): void
    {
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $pass->update(['checked_in_at' => now()]);
        $this->scanned($pass);
        $this->scan($pass->uid)->assertCreated()->assertJsonPath('response_schema.data.left', 1)->assertJsonPath('response_schema.data.note', null);
        $this->getJson("/events/crew/{$this->event->uid}/food/data")->assertOk()->assertJsonPath('response_schema.data.0', ['meal' => 'veg', 'label' => 'Veg', 'given' => 0, 'booked' => 1]);
        $this->assertSame(['scanned', 'scanned'], EventMealServing::query()->get()->pluck('status')->all());
    }

    public function test_never_more_than_is_left_also_with_two_counters_and_a_double_tap(): void
    {
        $pass = $this->registered($this->event, ['guests' => 2], ['veg' => 2, 'non_veg' => 1]);
        [$one, $two] = [$this->scanned($pass), $this->scanned($pass)];
        $this->refused($this->give($one, ['veg' => 3]), 'too_many', 'Only 2 Veg left on this pass.');
        $this->refused($this->give($one, ['jain' => 1]), 'too_many', 'Only 0 jain left on this pass.');
        $this->give($one, ['veg' => 0])->assertStatus(422);
        $this->give($one, [])->assertStatus(422);
        $this->give($one, ['veg' => -1])->assertStatus(422);

        $this->give($one, ['veg' => 2])->assertOk();
        // The same tap again; and the other counter, which still shows 2 Veg.
        $this->refused($this->give($one, ['veg' => 2]), 'given', 'This food is given already: scan the pass again for the rest.');
        $this->refused($this->give($two, ['veg' => 2, 'non_veg' => 1]), 'too_many', 'Only 0 Veg left on this pass.');
        $this->give($two, ['non_veg' => 1])->assertOk();
        $this->refused($this->give($two, ['non_veg' => 1]), 'already', 'Already given at 1:04 PM.');
        $this->getJson("/events/crew/{$this->event->uid}/food/data")->assertJsonPath('response_schema.data.0.given', 2)->assertJsonPath('response_schema.data.1.given', 1);
    }

    public function test_another_kind_chosen_after_eating_is_no_second_meal(): void
    {
        $pass = $this->registered($this->event, ['guests' => 1], ['veg' => 2]);
        $this->give($this->scanned($pass), ['veg' => 1])->assertOk();
        // One of the two is non-veg now: one meal is left of either kind.
        $pass->saveMeals(['veg' => 1, 'non_veg' => 1]);
        $this->scan($pass->uid)->assertCreated()->assertJsonPath('response_schema.data.left', 1)->assertJsonPath('response_schema.data.kinds.0.meal', 'non_veg');
        $pass->saveMeals(['non_veg' => 2]);
        $scan = $this->scan($pass->uid)->assertJsonPath('response_schema.data.left', 1)->json('response_schema.data.uid');
        $this->refused($this->give($scan, ['non_veg' => 2]), 'too_many', 'Only 1 left on this pass.');
        $this->give($scan, ['non_veg' => 1])->assertOk();
        $this->scan($pass->uid)->assertStatus(409);
    }

    public function test_undo_gives_it_back_once_and_the_row_stays(): void
    {
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $scan = $this->scanned($pass);
        $this->undo($scan)->assertStatus(409);
        $this->give($scan, ['veg' => 1])->assertOk();
        Carbon::setTestNow('2027-01-03 13:06:00');
        $this->undo($scan)->assertOk()->assertJsonPath('message', 'Undone for Asha Rao.')->assertJsonPath('response_schema.data.totals.0.given', 0);
        $this->undo($scan)->assertStatus(409);
        $row = EventMealServing::query()->sole();
        $this->assertSame(['undone', '2027-01-03 13:04:00', '2027-01-03 13:06:00', $this->ravi->id, 1], [$row->status, (string) $row->given_at, (string) $row->updated_at, (int) $row->updated_by, $row->items()->count()]);
        // Given from an undone scan: no; scanned again: yes.
        $this->refused($this->give($scan, ['veg' => 1]), 'undone', 'This was undone: scan the pass again.');
        $this->give($this->scanned($pass), ['veg' => 1])->assertOk();
    }

    public function test_no_food_without_a_confirmed_pass_of_this_event_with_a_meal(): void
    {
        $unpaid = $this->registered($this->event, ['status' => EventRegistration::STATUS_AWAITING_PAYMENT], ['veg' => 1]);
        $checking = $this->registered($this->event, ['status' => EventRegistration::STATUS_UNDER_REVIEW], ['veg' => 1]);
        $cancelled = $this->registered($this->event, ['status' => EventRegistration::STATUS_CANCELLED], ['veg' => 1]);
        $elsewhere = $this->registered($this->makeEvent($this->club, ['meal_mode' => 'included']), [], ['veg' => 1]);
        $none = $this->registered($this->event);
        $this->refused($this->scan($unpaid->uid), 'not_confirmed', 'Not paid yet: Asha Rao still has to pay.');
        $this->refused($this->scan($checking->uid), 'not_confirmed', 'Payment still being checked for Asha Rao.');
        $this->refused($this->scan($cancelled->uid), 'not_confirmed', 'This registration is cancelled.');
        $this->refused($this->scan($elsewhere->uid), 'other_event', 'This pass is for another event.');
        $this->refused($this->scan($none->uid), 'no_meal', 'No meal on this pass.');
        $this->refused($this->scan('nonsense'), 'not_found', 'No ticket with this code at this event.');
        $this->scan('')->assertStatus(422);
        $this->assertSame(0, EventMealServing::query()->count());

        // Cancelled between the scan and the food.
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $scan = $this->scanned($pass);
        $pass->update(['status' => EventRegistration::STATUS_CANCELLED]);
        $this->refused($this->give($scan, ['veg' => 1]), 'not_confirmed', 'This registration is cancelled.');
    }

    public function test_only_those_who_do_food_there_save_anything(): void
    {
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $scan = $this->scanned($pass);
        $other = $this->makeEvent($this->club, ['meal_mode' => 'included']);
        foreach ([$this->crew($this->event, [EventCrew::CHECK_IN]), $this->crew($other, [EventCrew::FOOD]), $this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Others'), 'admin')] as $user) {
            $this->actingAs($user);
            $this->scan($pass->uid)->assertNotFound();
            $this->give($scan, ['veg' => 1])->assertNotFound();
            $this->undo($scan)->assertNotFound();
        }
        // Nothing else of the rows can be written, and none deleted.
        $this->actingAs($this->ravi);
        $this->putJson(self::FOUNDATION.'/entity/update/event_meal_servings/'.$scan, ['status' => 'given'])->assertNotFound();
        $this->deleteJson(self::FOUNDATION.'/entity/delete/event_meal_servings/'.$scan)->assertNotFound();
        $this->postJson(self::FOUNDATION.'/business-entity/store/'.MealServingRules::SERVING, ['meals' => ['veg' => 1]])->assertNotFound();
        $this->assertSame('scanned', EventMealServing::query()->sole()->status);
        // The admin does food too.
        $this->actingAs($this->admin);
        $this->give($scan, ['veg' => 1])->assertOk();
        $this->get("/events/crew/{$this->event->uid}/food")->assertOk()->assertSee('Food given');
    }
}
