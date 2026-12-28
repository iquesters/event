<?php

namespace Iquesters\Event\Tests\Unit;

use Carbon\Carbon;
use Iquesters\Event\Support\AgendaTimes;
use Iquesters\Event\Support\AgendaTimesResult;
use PHPUnit\Framework\TestCase;

/** The rules for changing a session's time: what happens to the later ones in its room. */
class AgendaTimesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-03 11:10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The spec's morning: a talk that is on, tea, a panel, and lunch at a fixed time. */
    private function morning(array $changes = []): array
    {
        $sessions = [];
        foreach ($changes + ['Talk' => ['11:00', '11:30'], 'Tea' => ['11:30', '11:50'], 'Panel' => ['11:50', '12:30'], 'Lunch' => ['12:30', '13:30', 'fixed']] as $title => $session) {
            if ($session) {
                $sessions[] = [
                    'uid' => $title, 'title' => $title, 'starts_at' => $this->at($session[0]), 'ends_at' => $session[1] ? $this->at($session[1]) : null,
                    'is_fixed' => ($session[2] ?? '') === 'fixed', 'live' => $title === 'Talk' && ($session[2] ?? '') !== 'planned',
                ];
            }
        }
        usort($sessions, fn (array $a, array $b) => $a['starts_at'] <=> $b['starts_at']);

        return $sessions;
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse('2027-01-03 '.$time, 'UTC');
    }

    private function change(string $newEnd, ?string $later, array $changes = [], string $uid = 'Talk', ?string $closes = null): AgendaTimesResult
    {
        return (new AgendaTimes($closes ? $this->at($closes) : null))->change($this->morning($changes), $uid, $this->at($newEnd), $later);
    }

    /** @return array<string, string> title => "11:00-11:40" */
    private function times(AgendaTimesResult $result): array
    {
        return array_map(fn (array $t) => $t['starts_at']->format('H:i').'-'.$t['ends_at']?->format('H:i'), $result->times);
    }

    public function test_more_time_asks_and_moves_or_keeps_the_later_ones(): void
    {
        $asked = $this->change('11:40', null);
        $this->assertTrue($asked->mustChoose());
        $this->assertSame([], $asked->times);

        $move = ['Talk' => '11:00-11:40', 'Tea' => '11:40-12:00', 'Panel' => '12:00-12:40'];
        $this->assertSame($move, $this->times($asked->move));
        $this->assertSame(['Panel runs 10 min into Lunch.'], $asked->move->warnings);
        $keep = ['Talk' => '11:00-11:40', 'Tea' => '11:40-11:50'];
        $this->assertSame($keep, $this->times($asked->keep));
        $this->assertSame([], $asked->keep->warnings);

        // Chosen: the same results.
        $this->assertSame($move, $this->times($this->change('11:40', 'move')));
        $this->assertSame($keep, $this->times($this->change('11:40', 'keep')));

        // Nothing left of the next one.
        $refused = $this->change('11:50', 'keep');
        $this->assertSame(['Tea would have no time left.', []], [$refused->refused, $refused->times]);
        $this->assertSame('Tea would have no time left.', $this->change('11:50', null)->keep->refused);
    }

    public function test_free_time_is_used_first(): void
    {
        // Right after it: nobody is asked and nothing else changes.
        $this->assertSame(['Talk' => '11:00-11:40'], $this->times($this->change('11:40', null, ['Tea' => ['11:45', '11:50']])));
        // Later on: what comes after the free time stays.
        $this->assertSame(['Talk' => '11:00-11:40', 'Tea' => '11:40-12:00'], $this->times($this->change('11:40', 'move', ['Panel' => ['12:05', '12:30']])));
        // The last one, or all that follow are over.
        $this->assertSame(['Talk' => '11:00-11:40'], $this->times($this->change('11:40', null, ['Tea' => null, 'Panel' => null, 'Lunch' => null])));
    }

    public function test_a_fixed_one_never_moves(): void
    {
        $result = $this->change('11:40', null, ['Tea' => ['11:30', '11:50', 'fixed']]);
        $this->assertFalse($result->mustChoose());
        $this->assertSame(['Talk' => '11:00-11:40'], $this->times($result));
        $this->assertSame(['Talk runs 10 min into Tea.'], $result->warnings);
    }

    public function test_less_time_and_ending_early(): void
    {
        // The later ones stay, unless the organiser moves them; and only up to the fixed one.
        $keep = ['Talk' => '11:00-11:20'];
        $forward = ['Tea' => '11:20-11:40', 'Panel' => '11:40-12:20'];
        $asked = $this->change('11:20', null);
        $this->assertTrue($asked->mustChoose());
        $this->assertSame([[], $keep, $keep + $forward], [$asked->times, $this->times($asked->keep), $this->times($asked->move)]);
        $this->assertSame($keep, $this->times($this->change('11:20', 'keep')));
        $this->assertSame($keep + $forward, $this->times($this->change('11:20', 'move')));
        // Nothing could move: nobody is asked.
        $this->assertSame($keep, $this->times($this->change('11:20', null, ['Tea' => ['11:35', '11:50']])));
        $this->assertSame($keep, $this->times($this->change('11:20', null, ['Tea' => ['11:30', '11:50', 'fixed']])));
        // … or the first free time.
        $this->assertSame(['Talk' => '11:00-11:20', 'Tea' => '11:20-11:40'], $this->times($this->change('11:20', 'move', ['Panel' => ['11:55', '12:30']])));
        $this->assertSame(['Talk' => '11:00-11:20'], $this->times($this->change('11:20', 'move', ['Tea' => ['11:35', '11:50']])));

        // Ended 10 minutes early: the session itself isn't in it.
        $this->assertSame($forward, $this->times((new AgendaTimes)->endedEarly($this->morning(), 'Talk', 10)));
        $this->assertSame([], (new AgendaTimes)->endedEarly($this->morning(['Tea' => ['11:30', '11:50', 'fixed']]), 'Talk', 10)->times);
    }

    public function test_what_can_not_be(): void
    {
        $this->assertSame('It must end after it starts.', $this->change('11:00', null)->refused);
        $this->assertSame('It can\'t end before now.', $this->change('11:10', null)->refused);
        // Not started yet: it may be shorter than now.
        $this->assertNull($this->change('11:10', null, ['Talk' => ['11:00', '11:30', 'planned']])->refused);
    }

    public function test_past_the_closing_time_is_a_warning(): void
    {
        $result = $this->change('11:40', 'move', ['Lunch' => null], closes: '12:35');
        $this->assertSame('12:00-12:40', $this->times($result)['Panel']);
        $this->assertSame(['Panel ends after the day closes.'], $result->warnings);
        $this->assertSame([], $this->change('11:40', 'move', ['Lunch' => null], closes: '12:40')->warnings);
    }

    public function test_one_without_a_known_end(): void
    {
        // The last one, and the day has no closing time: it only starts later.
        $rest = ['Tea' => ['11:30', null], 'Panel' => null, 'Lunch' => null];
        $this->assertSame(['Talk' => '11:00-11:40', 'Tea' => '11:40-'], $this->times($this->change('11:40', 'move', $rest)));
        $this->assertSame(['Talk' => '11:00-11:40', 'Tea' => '11:40-'], $this->times($this->change('11:40', 'keep', $rest)));
    }
}
