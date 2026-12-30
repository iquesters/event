<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\TestCase;

/** A ticket's 6-character code: made for every ticket, given to its owner, typed in at check-in and at the food counter. */
class TicketCodeTest extends TestCase
{
    use WithCrew;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
        $this->event = $this->makeEvent($this->club, ['meal_mode' => 'included']);
    }

    private function look(string $code, ?Event $event = null)
    {
        return $this->postJson('/events/manage/'.($event ?? $this->event)->uid.'/check-in', ['code' => $code]);
    }

    private function food(string $code)
    {
        return $this->postJson(self::FOUNDATION.'/entity/store/event_meal_servings?event='.$this->event->uid, ['code' => $code]);
    }

    public function test_every_ticket_has_a_code_of_its_own_in_its_event(): void
    {
        $codes = collect(range(1, 30))->map(fn () => $this->registered($this->event)->fresh()->short_code);
        $this->assertCount(30, $codes->unique());
        $codes->each(fn (string $code) => $this->assertMatchesRegularExpression('/^[2-9BCDFGHJKMNPQRSTVWXYZ]{6}$/', $code));

        // Two events may have the same one; the same event never.
        $code = $codes->first();
        $same = $this->registered($this->makeEvent($this->club));
        DB::table('event_registrations')->where('id', $same->id)->update(['short_code' => $code]);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('event_registrations')->where('event_id', $this->event->id)->where('short_code', '!=', $code)->limit(1)->update(['short_code' => $code]);
    }

    public function test_registrations_from_before_get_their_code_from_the_migration_or_when_first_opened(): void
    {
        [$old, $older] = [$this->registered($this->event), $this->registered($this->event)];
        DB::table('event_registrations')->update(['short_code' => null, 'updated_at' => '2026-12-01 10:00:00']);
        (require __DIR__.'/../../database/migrations/2026_12_29_000003_add_short_code_to_event_registrations.php')->up();
        $codes = DB::table('event_registrations')->pluck('short_code', 'id');
        $this->assertCount(2, $codes->filter()->unique());
        $this->assertSame(['2026-12-01 10:00:00'], DB::table('event_registrations')->distinct()->pluck('updated_at')->all());
        // Run again after it stopped half way: what is there stays.
        DB::table('event_registrations')->where('id', $old->id)->update(['short_code' => null]);
        (require __DIR__.'/../../database/migrations/2026_12_29_000003_add_short_code_to_event_registrations.php')->up();
        $this->assertSame($codes[$older->id], $older->fresh()->short_code);
        $this->assertNotNull($old->fresh()->short_code);

        DB::table('event_registrations')->where('id', $old->id)->update(['short_code' => null]);
        $opened = $this->actingAs($old->user)->getJson('/api/event/v1/me/registrations/'.$old->uid)->assertOk()->json('response_schema.data.short_code');
        $this->assertSame([$opened, 6], [$old->fresh()->short_code, strlen($opened)]);
        $this->getJson('/api/event/v1/me/registrations/'.$old->uid)->assertJsonPath('response_schema.data.short_code', $opened);
    }

    public function test_it_is_shown_only_with_the_pass(): void
    {
        $paying = $this->registered($this->event, ['status' => EventRegistration::STATUS_AWAITING_PAYMENT]);
        $show = fn () => $this->actingAs($paying->user)->getJson('/api/event/v1/me/registrations/'.$paying->uid)->assertOk()->json('response_schema.data');
        $this->assertSame([null, null], [$show()['pass_code'], $show()['short_code']]);
        $paying->update(['status' => EventRegistration::STATUS_REGISTERED]);
        $this->assertSame([$paying->uid, $paying->fresh()->short_code], [$show()['pass_code'], $show()['short_code']]);
        $this->event->update(['status' => Event::STATUS_CANCELLED]);
        $this->assertSame([null, null], [$show()['pass_code'], $show()['short_code']]);
    }

    public function test_the_code_works_like_the_qr_at_check_in_and_for_food_however_it_is_typed(): void
    {
        $this->actingAs($this->crew($this->event, [EventCrew::CHECK_IN, EventCrew::FOOD]));
        $pass = $this->registered($this->event, [], ['veg' => 1]);
        $short = $pass->fresh()->short_code;
        $ways = [$short, strtolower($short), substr($short, 0, 3).' '.substr($short, 3), ' '.substr($short, 0, 3).'-'.substr($short, 3).' ', $pass->uid, strtoupper($pass->uid)];
        foreach ($ways as $code) {
            $this->look($code)->assertOk()->assertJsonPath('response_schema.data.uid', $pass->uid)->assertJsonPath('response_schema.data.people.0.name', 'Asha Rao');
            $this->food($code)->assertCreated()->assertJsonPath('response_schema.data.title', 'Asha Rao, 1 person');
        }
    }

    public function test_a_code_counts_only_at_its_own_event(): void
    {
        $this->actingAs($this->admin);
        $foreign = $this->registered($this->makeEvent($this->club), [], ['veg' => 1])->fresh();
        $short = $foreign->short_code;
        $shown = [$short => substr($short, 0, 3).' '.substr($short, 3), ' abc-def ' => 'ABC DEF', 'https://example.test/'.str_repeat('x', 60) => 'https://example.test/'.str_repeat('x', 19).'...'];
        foreach ($shown as $code => $words) {
            $this->look($code)->assertStatus(422)->assertJsonPath('response_schema.errors.code', 'not_found')->assertJsonPath('message', "No ticket with the code {$words} at this event.");
            $this->food($code)->assertStatus(409)->assertJsonPath('message', "No ticket with the code {$words} at this event.");
        }
        $this->assertNull($foreign->fresh()->checked_in_at);
    }
}
