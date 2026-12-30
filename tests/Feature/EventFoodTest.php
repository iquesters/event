<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventMealServingItem;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventMeals;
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

    /** One person's food (their place on the pass), or, from a free pass, a meal of this kind. */
    private function give(string $scan, int|string $who): TestResponse
    {
        return $this->postJson(self::FOUNDATION.'/entity/store/event_meal_serving_items?scan='.$scan, is_int($who) ? ['person' => $who] : ['meal' => $who]);
    }

    private function undo(string $item): TestResponse
    {
        return $this->putJson(self::FOUNDATION.'/entity/update/event_meal_serving_items/'.$item, ['undo' => true]);
    }

    /** A paid pass: [name => meal or none]. */
    private function named(array $people): EventRegistration
    {
        $pass = $this->registered($this->event, ['guests' => count($people) - 1, 'name' => array_key_first($people)], array_count_values(array_filter($people)));
        $pass->savePeople(array_map(fn (string $name, ?string $meal) => ['name' => $name, 'meal' => $meal], array_keys($people), $people));

        return $pass->fresh();
    }

    /** The rows as the page shows them: [name, meal, when, why nothing]. */
    private function rows(TestResponse $answer, string $in = 'data'): array
    {
        return array_map(fn (array $row) => [$row['name'], $row['meal']['label'] ?? null, $row['done'], $row['none']], $answer->json("response_schema.{$in}.people"));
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

    public function test_each_person_gets_their_own_food_and_who_is_without_is_first(): void
    {
        $pass = $this->named(['Asha Rao' => 'veg', 'Ravi Rao' => 'non_veg', 'Mina Rao' => null, 'Tuli Rao' => 'veg']);
        $answer = $this->scan($pass->uid)->assertCreated()->assertJsonPath('response_schema.data.title', '4 people')->assertJsonPath('response_schema.data.short_code', $pass->fresh()->short_code)
            ->assertJsonPath('response_schema.data.note', 'Not checked in yet.')
            ->assertJsonPath('response_schema.data.people.0.meal', ['label' => 'Veg', 'mark' => 'veg'])->assertJsonPath('response_schema.data.people.1.meal', ['label' => 'Non-veg', 'mark' => 'non_veg']);
        $this->assertSame([['Asha Rao', 'Veg', null, null], ['Ravi Rao', 'Non-veg', null, null], ['Tuli Rao', 'Veg', null, null], ['Mina Rao', null, null, 'No meal']], $this->rows($answer));
        // The scan is saved with its time and person; nobody has food yet.
        $scan = EventMealServing::query()->sole();
        $this->assertSame([$pass->id, 'scanned', '2027-01-03 13:04:00', $this->ravi->id, 0], [$scan->registration_id, $scan->status, (string) $scan->created_at, (int) $scan->created_by, $scan->items()->count()]);

        // The other counter's crew gives it, a minute later.
        Carbon::setTestNow('2027-01-03 13:05:00');
        $meera = $this->crew($this->event, [EventCrew::FOOD]);
        $this->actingAs($meera);
        $this->give($scan->uid, 1)->assertCreated()->assertJsonPath('message', 'Food given: Ravi Rao.')
            ->assertJsonPath('response_schema.data.totals', [['meal' => 'veg', 'label' => 'Veg', 'given' => 0, 'booked' => 2], ['meal' => 'non_veg', 'label' => 'Non-veg', 'given' => 1, 'booked' => 1]]);
        $item = EventMealServingItem::query()->sole();
        $this->assertSame([1, 'non_veg', 'given', '2027-01-03 13:05:00', $meera->id], [$item->person, $item->meal, $item->status, (string) $item->given_at, $item->given_by]);

        // Later, the same pass: those still without food first, below them who has it and since when.
        Carbon::setTestNow('2027-01-03 13:20:00');
        $second = $this->scan($pass->uid)->assertCreated();
        $this->assertSame([['Asha Rao', 'Veg', null, null], ['Tuli Rao', 'Veg', null, null], ['Ravi Rao', 'Non-veg', 'Given 3 Jan, 1:05 PM', null], ['Mina Rao', null, null, 'No meal']], $this->rows($second));
        foreach ([0, 3] as $person) {
            $this->give($second->json('response_schema.data.uid'), $person)->assertCreated();
        }

        // All given: refused, no scan saved, and the page still shows who and when. Also on the event's second day.
        Carbon::setTestNow('2027-01-04 13:00:00');
        $this->refused($all = $this->scan($pass->uid), 'already', 'All the food on this pass is given.');
        $this->assertSame(['Asha Rao', 'Veg', 'Given 3 Jan, 1:20 PM', null], $this->rows($all, 'errors')[0]);
        $this->assertSame(2, EventMealServing::query()->count());

        // The log: no name.
        $log = Activity::query()->with('metas')->where('action', 'like', 'event.food%')->orderBy('id')->get();
        $this->assertSame(['event.food_scanned', 'event.food_given', 'event.food_scanned', 'event.food_given', 'event.food_given'], $log->pluck('action')->all());
        $this->assertStringNotContainsString('Rao', $log->toJson());
    }

    public function test_a_free_pass_does_not_say_who_eats_what_so_its_rows_are_meals(): void
    {
        $pass = $this->registered($this->event, ['guests' => 2], ['veg' => 2, 'non_veg' => 1]);
        $answer = $this->scan($pass->uid)->assertCreated()->assertJsonPath('response_schema.data.title', 'Asha Rao, 3 people');
        $this->assertSame([['', 'Veg', null, null], ['', 'Veg', null, null], ['', 'Non-veg', null, null]], $this->rows($answer));
        $scan = $answer->json('response_schema.data.uid');
        $this->assertSame([['', 'Veg', null, null], ['', 'Non-veg', null, null], ['', 'Veg', 'Given 3 Jan, 1:04 PM', null]], $this->rows($this->give($scan, 'veg')->assertCreated()->assertJsonPath('message', 'Food given: Veg.')));
        $this->give($scan, 'veg')->assertCreated();
        $this->refused($this->give($scan, 'veg'), 'already', 'No Veg left on this pass.');
        $this->refused($this->give($scan, 'jain'), 'already', 'No jain left on this pass.');
        $this->assertNull(EventMealServingItem::query()->first()->person);
    }

    public function test_scanned_and_never_given_counts_as_nothing(): void
    {
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $pass->update(['checked_in_at' => now()]);
        $this->scanned($pass);
        $this->scan($pass->uid)->assertCreated()->assertJsonPath('response_schema.data.people.0.done', null)->assertJsonPath('response_schema.data.note', null);
        $this->getJson("/events/crew/{$this->event->uid}/food/data")->assertOk()->assertJsonPath('response_schema.data.0', ['meal' => 'veg', 'label' => 'Veg', 'given' => 0, 'booked' => 1]);
        $this->assertSame(['scanned', 'scanned'], EventMealServing::query()->get()->pluck('status')->all());
    }

    public function test_never_twice_also_with_two_counters_and_a_double_slide(): void
    {
        $pass = $this->named(['Asha Rao' => 'veg', 'Ravi Rao' => null]);
        [$one, $two] = [$this->scanned($pass), $this->scanned($pass)];
        foreach ([2, -1] as $nobody) {
            $this->give($one, $nobody)->assertStatus(422);
        }
        $this->give($one, 'veg')->assertStatus(422);
        $this->refused($this->give($one, 1), 'no_meal', 'No meal for Ravi Rao.');
        $this->give($one, 0)->assertCreated();
        // The same slide again; and the other counter, which still shows it: it gets the pass as it is.
        $this->refused($this->give($one, 0), 'already', 'Asha Rao has their food already.');
        $this->refused($again = $this->give($two, 0), 'already', 'Asha Rao has their food already.');
        $this->assertSame(['Asha Rao', 'Veg', 'Given 3 Jan, 1:04 PM', null], $this->rows($again, 'errors')[0]);
        $this->assertSame(1, EventMealServingItem::query()->count());
    }

    public function test_another_kind_chosen_after_eating_is_no_second_meal(): void
    {
        $pass = $this->registered($this->event, ['guests' => 1], ['veg' => 2]);
        $scan = $this->scanned($pass);
        $this->give($scan, 'veg')->assertCreated();
        // Both are non-veg now: one meal is left.
        $pass->saveMeals(['non_veg' => 2]);
        $this->give($scan, 'non_veg')->assertCreated();
        $this->refused($this->give($scan, 'non_veg'), 'already', 'No Non-veg left on this pass.');

        $named = $this->named(['Asha Rao' => 'veg']);
        $this->give($this->scanned($named), 0)->assertCreated();
        $named->savePeople([['name' => 'Asha Rao', 'meal' => 'non_veg']]);
        $this->refused($this->scan($named->uid), 'already', 'All the food on this pass is given.');
    }

    public function test_an_admin_undoes_one_persons_food_and_the_row_stays_crew_cannot(): void
    {
        $pass = $this->named(['Asha Rao' => 'veg', 'Ravi Rao' => 'veg']);
        $scan = $this->scanned($pass);
        $this->give($scan, 0)->assertCreated();
        $this->give($scan, 1)->assertCreated();
        $item = EventMealServingItem::query()->where('person', 0)->sole();
        $this->undo($item->uid)->assertNotFound();
        $this->get("/events/crew/{$this->event->uid}/food")->assertOk()->assertSee('undo: false ?', false)->assertSeeInOrder(['class="breadcrumb"', route('events.crew.show', $this->event->uid), 'Crew', 'Food'], false)->assertDontSee('ui-page-tabs');
        $this->assertSame('given', $item->fresh()->status);

        $this->actingAs($this->admin);
        $this->get("/events/crew/{$this->event->uid}/food")->assertOk()->assertSee('undo: true ?', false)->assertViewHas('totals', fn (array $kinds) => [$kinds[0]['label'], $kinds[0]['given'], $kinds[0]['booked']] === ['Veg', 2, 2])->assertSeeInOrder(['id="scan-numbers"', 'Scan Pass', 'start: { totals: ['], false);
        // Also hours later, by scanning the pass: each row says which meal it is.
        Carbon::setTestNow('2027-01-03 16:00:00');
        $this->assertSame($item->uid, $this->scan($pass->uid)->assertStatus(409)->json('response_schema.errors.people.0.uid'));
        $back = $this->undo($item->uid)->assertOk()->assertJsonPath('message', 'Undone: Asha Rao.')->assertJsonPath('response_schema.data.totals.0.given', 1)->assertJsonPath('response_schema.data.uid', $scan);
        $this->assertSame([['Asha Rao', 'Veg', null, null], ['Ravi Rao', 'Veg', 'Given 3 Jan, 1:04 PM', null]], $this->rows($back));
        $this->undo($item->uid)->assertStatus(409);
        $row = $item->fresh();
        $this->assertSame(['undone', '2027-01-03 13:04:00', '2027-01-03 16:00:00', $this->admin->id], [$row->status, (string) $row->given_at, (string) $row->updated_at, (int) $row->updated_by]);
        // Given again.
        $this->actingAs($this->ravi);
        $this->give($scan, 0)->assertCreated();
    }

    public function test_the_mark_in_front_of_a_meal(): void
    {
        $marks = ['veg' => 'veg', 'jain' => 'veg', 'vegan' => 'veg', 'non_veg' => 'non_veg', 'Non-veg' => 'non_veg', 'nonveg' => 'non_veg', 'eggs' => null];
        $this->assertSame($marks, array_combine(array_keys($marks), array_map(EventMeals::mark(...), array_keys($marks))));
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
        $this->refused($this->scan('nonsense'), 'not_found', 'No ticket with the code nonsense at this event.');
        $this->scan('')->assertStatus(422);
        $this->assertSame(0, EventMealServing::query()->count());

        // Cancelled between the scan and the food.
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $scan = $this->scanned($pass);
        $pass->update(['status' => EventRegistration::STATUS_CANCELLED]);
        $this->refused($this->give($scan, 'veg'), 'not_confirmed', 'This registration is cancelled.');
    }

    public function test_only_those_who_do_food_there_save_anything(): void
    {
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $scan = $this->scanned($pass);
        $this->give($scan, 'veg')->assertCreated();
        $item = EventMealServingItem::query()->sole()->uid;
        $other = $this->makeEvent($this->club, ['meal_mode' => 'included']);
        foreach ([$this->crew($this->event, [EventCrew::CHECK_IN]), $this->crew($other, [EventCrew::FOOD]), $this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Others'), 'admin')] as $user) {
            $this->actingAs($user);
            $this->scan($pass->uid)->assertNotFound();
            $this->give($scan, 'veg')->assertNotFound();
            $this->undo($item)->assertNotFound();
        }
        // Nothing else of the rows can be written, and none deleted.
        $this->actingAs($this->ravi);
        foreach (['event_meal_servings/'.$scan, 'event_meal_serving_items/'.$item] as $row) {
            $this->putJson(self::FOUNDATION.'/entity/update/'.$row, ['status' => 'given'])->assertNotFound();
            $this->deleteJson(self::FOUNDATION.'/entity/delete/'.$row)->assertNotFound();
        }
        $this->postJson(self::FOUNDATION.'/entity/store/event_meal_serving_items', ['meal' => 'veg'])->assertNotFound();
        $this->assertSame(['scanned', 'given'], [EventMealServing::query()->sole()->status, EventMealServingItem::query()->sole()->status]);
        // The admin does food too.
        $this->actingAs($this->admin);
        $second = $this->registered($this->event, [], ['veg' => 1]);
        $this->give($this->scanned($second), 'veg')->assertCreated();
        $this->get("/events/crew/{$this->event->uid}/food")->assertOk()->assertSee('Give Food');
    }
}
