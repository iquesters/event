<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Contracts\MembershipDetails;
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

    public function test_an_organisations_own_member_questions_are_columns_to_choose(): void
    {
        $school = $this->makeOrganisation('School');
        $club = $this->makeOrganisation('Club');
        $event = $this->makeEvent($school);
        $this->makeEvent($club);
        $report = new RegistrationsReport;
        $own = fn (array $ids) => array_filter($report->columns(new ReportScope($ids)), fn ($key) => str_starts_with($key, 'member_'), ARRAY_FILTER_USE_KEY);
        $this->app->offsetUnset(MembershipDetails::class);
        $this->assertSame([], $own([$school->id]), 'no membership module');

        $this->app->instance(MembershipDetails::class, new class($school->id) implements MembershipDetails
        {
            public function __construct(private int $schoolId) {}

            public function memberLabel(Event $event): string
            {
                return 'Alumnus';
            }

            public function fields(Event $event): array
            {
                return (int) $event->organisation_id !== $this->schoolId ? [] : [
                    ['id' => 'school_level', 'label' => 'Studied up to', 'type' => 'select', 'options' => [['value' => 'isc', 'label' => 'ISC']]],
                    ['id' => 'school_year', 'label' => 'Year of passing', 'type' => 'number'],
                    ['id' => "x' OR 1=1", 'label' => 'Bad', 'type' => 'text'],
                ];
            }

            public function validate(Event $event, array $values): array
            {
                return [[], []];
            }

            public function prefill(Event $event, $user): array
            {
                return [];
            }
        });

        // Only the organisation that asks them has them; together: both have the list.
        $this->assertSame([], $own([$club->id]));
        $this->assertSame([], $own([]));
        $this->assertSame(['member_school_level', 'member_school_year'], array_keys($own([$school->id])));
        $columns = $own([$school->id, $club->id]);
        $this->assertSame(['Studied up to', 'Year of passing'], array_values(array_column($columns, 'label')));
        $this->assertSame([false, false], array_values(array_column($columns, 'default')));
        $this->assertSame(['isc' => ['ISC', 'plain']], $columns['member_school_level']['options']);

        // The answers of the person registering, never a guest's; a registration without any: empty.
        $this->register($event, 1, EventRegistration::STATUS_REGISTERED);
        $this->register($event, 0, EventRegistration::STATUS_REGISTERED);
        EventRegistration::query()->orderBy('id')->first()->savePeople([
            ['role' => 'registrant', 'name' => 'Asha', 'member' => true, 'member_input' => ['school_level' => 'isc', 'school_year' => 2005]],
            ['role' => 'guest', 'name' => 'Priya', 'member' => true, 'member_input' => ['school_level' => 'icse', 'school_year' => 1999]],
        ]);
        $query = $report->query(new ReportScope([$school->id]));
        foreach ($columns as $key => $column) {
            $query->selectRaw("{$column['sql']} as {$key}");
        }
        $rows = $query->orderByRaw($columns['member_school_year']['sql'].' desc')->get();
        // Their filters come with the column: the choices of a list, or the numbers answered (not a guest's).
        $filters = array_filter($report->filters(new ReportScope([$school->id])), fn ($key) => str_starts_with($key, 'member_'), ARRAY_FILTER_USE_KEY);
        $this->assertSame(['member_school_level' => ['isc' => 'ISC'], 'member_school_year' => [2005 => '2005']], array_map(fn ($f) => $f['options'], $filters));
        $this->assertSame(array_keys($filters), array_values(array_column($filters, 'column')));
        foreach (['2005' => 1, '1999' => 0] as $year => $count) {
            $this->assertSame($count, $report->query(new ReportScope([$school->id]))->whereRaw($filters['member_school_year']['sql'].' = ?', [(string) $year])->count());
        }
        $this->assertArrayNotHasKey('member_school_year', $report->filters(new ReportScope([$club->id])));
        $this->assertArrayNotHasKey('organisation', $report->filters(new ReportScope([$school->id, $club->id])), 'chosen at the top of the page');
        $this->assertSame([['isc', '2005'], [null, null]], $rows->map(fn ($r) => [$r->member_school_level, $r->member_school_year])->all());

        // Sorted as numbers, though kept as text: 9 before 10 before 2005.
        foreach ([10, 9] as $year) {
            $this->register($event, 0, EventRegistration::STATUS_REGISTERED);
            EventRegistration::query()->latest('id')->first()->savePeople([['role' => 'registrant', 'name' => 'Bina', 'member' => true, 'member_input' => ['school_year' => $year]]]);
        }
        $year = $columns['member_school_year'];
        $this->assertSame(['9', '10', '2005'], $report->query(new ReportScope([$school->id]))->selectRaw("{$year['sql']} as answer")
            ->orderByRaw("{$year['sort']} asc")->pluck('answer')->filter()->values()->all());
    }
}
