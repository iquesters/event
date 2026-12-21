<?php

namespace Iquesters\Event\Tests\Unit;

use Iquesters\Event\Support\PassesLeft;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** When an event says "Filling fast", "Only N left" and "Sold out": by the share left, for any size. */
class PassesLevelTest extends TestCase
{
    /** @return array<string, array{0: int, 1: int, 2: int}> total, the most left for "Only N left", the most left for "Filling fast" */
    public static function sizes(): array
    {
        return [
            'two' => [2, 1, 1],
            'five' => [5, 2, 2],
            'twenty' => [20, 3, 6],
            'a hundred' => [100, 10, 30],
            'a thousand' => [1000, 50, 300],
        ];
    }

    #[DataProvider('sizes')]
    public function test_the_words_follow_the_share_left(int $total, int $low, int $filling): void
    {
        $this->assertSame(PassesLeft::SOLD_OUT, PassesLeft::level(0, $total));
        for ($left = 1; $left <= $total; $left++) {
            $expected = $left <= $low ? PassesLeft::LOW : ($left <= $filling ? PassesLeft::FILLING_FAST : PassesLeft::AVAILABLE);
            $this->assertSame($expected, PassesLeft::level($left, $total), "{$left} of {$total}");
        }
    }

    public function test_no_limit_says_nothing_and_one_place_only_sells_out(): void
    {
        $this->assertSame(PassesLeft::AVAILABLE, PassesLeft::level(null, null));
        $this->assertSame(PassesLeft::AVAILABLE, PassesLeft::level(1, 1));
        $this->assertSame(PassesLeft::SOLD_OUT, PassesLeft::level(0, 1));
    }
}
