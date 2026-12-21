<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Reports\EventNumbers;
use Iquesters\Event\Reports\RegistrationsReport;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;

class ReportsTest extends TestCase
{
    private function register(Event $event, int $guests, string $status, array $attributes = []): void
    {
        EventRegistration::query()->forceCreate($attributes + ['event_id' => $event->id, 'user_id' => $this->makeUser()->id, 'status' => $status, 'guests' => $guests]);
    }

    public function test_the_registrations_numbers_and_report(): void
    {
        $mine = $this->makeOrganisation('Mine');
        $coming = $this->makeEvent($mine);
        $over = $this->makeEvent($mine, ['title' => 'Last year', 'starts_at' => now()->subYear(), 'ends_at' => now()->subYear()->addHour()]);
        $this->makeEvent($mine, ['title' => 'Not yet', 'status' => Event::STATUS_DRAFT]);
        $this->register($coming, 2, EventRegistration::STATUS_REGISTERED, ['name' => 'Asha Rao']);
        $this->register($coming, 0, EventRegistration::STATUS_AWAITING_PAYMENT);
        $this->register($coming, 5, EventRegistration::STATUS_CANCELLED);
        $this->register($over, 1, EventRegistration::STATUS_REGISTERED, ['checked_in_at' => now()->subYear()]);
        $this->register($this->makeEvent($this->makeOrganisation('Other')), 9, EventRegistration::STATUS_REGISTERED);
        $scope = new ReportScope([$mine->id]);

        // Upcoming events, people expected (1 + guests), new this month, checked in this month.
        $this->assertEquals([1, 3, 3, 0], array_column((new EventNumbers)->numbers($scope), 'value'));

        $report = collect(app()->tagged(Report::TAG))->first(fn (Report $r) => $r->key() === 'registrations');
        $this->assertInstanceOf(RegistrationsReport::class, $report);
        $query = $report->query($scope);
        foreach ($report->totals() as $key => $total) {
            $query->selectRaw("{$total['sql']} as t_{$key}");
        }
        $totals = $query->first();
        $this->assertEquals([3, 6, 1, 1, 0, 4], [$totals->t_registrations, $totals->t_people, $totals->t_came, $totals->t_cancelled, $totals->t_paid, $totals->t_all]);

        $query = $report->query($scope);
        foreach ($report->columns($scope) as $key => $column) {
            $query->selectRaw("{$column['sql']} as col_{$key}");
        }
        $rows = $query->orderBy('event_registrations.id')->get();
        $this->assertSame('Asha Rao', $rows[0]->col_name);
        $this->assertNotEmpty($rows[1]->col_name, "the account's name when the registration has none");
        $this->assertSame(['no', 'no', 'no', 'yes'], $rows->pluck('col_checked_in')->all());

        $filters = $report->filters($scope);
        $this->assertEqualsCanonicalizing(Event::query()->where('organisation_id', $mine->id)->pluck('uid')->all(), array_keys($filters['event']['options']));
        foreach ($filters as $filter) {
            $report->query($scope)->whereRaw("{$filter['sql']} = ?", ['x'])->count();
        }
        $this->assertCount(3, $report->cards($scope));
    }
}
