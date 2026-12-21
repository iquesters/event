<?php

namespace Iquesters\Event\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Foundation\Support\LocalTime;

/** Who registered for the organisation's events, and who came: one row per registration. */
class RegistrationsReport extends Report
{
    private const TONES = [
        EventRegistration::STATUS_REGISTERED => 'good',
        EventRegistration::STATUS_AWAITING_PAYMENT => 'wait',
        EventRegistration::STATUS_UNDER_REVIEW => 'wait',
        EventRegistration::STATUS_CANCELLED => 'off',
    ];

    private const CAME = ['yes' => ['Checked in', 'good'], 'no' => ['Not checked in', 'off']];

    private const CAME_SQL = "CASE WHEN event_registrations.checked_in_at IS NULL THEN 'no' ELSE 'yes' END";

    private const ACTIVE_SQL = "event_registrations.status <> 'cancelled'";

    public function key(): string
    {
        return 'registrations';
    }

    public function title(): string
    {
        return 'Registrations';
    }

    public function group(): string
    {
        return 'Events';
    }

    public function description(): string
    {
        return 'Who registered for your events, how many people they bring, and who came.';
    }

    public function icon(): string
    {
        return 'fas fa-ticket';
    }

    public function query(ReportScope $scope): Builder
    {
        return DB::table('event_registrations')
            ->join('events', 'events.id', '=', 'event_registrations.event_id')
            ->join('organisations', 'organisations.id', '=', 'events.organisation_id')
            ->leftJoin('users', 'users.id', '=', 'event_registrations.user_id')
            ->leftJoin('orders', 'orders.id', '=', 'event_registrations.order_id')
            ->whereIn('events.organisation_id', $scope->organisationIds);
    }

    public function dateColumn(): string
    {
        return 'event_registrations.created_at';
    }

    public function dateLabel(): string
    {
        return 'Registered on';
    }

    public function columns(ReportScope $scope): array
    {
        return [
            'date' => ['label' => 'Registered on', 'type' => 'datetime', 'sql' => 'event_registrations.created_at'],
            'event' => ['label' => 'Event', 'type' => 'text', 'sql' => 'events.title', 'search' => true],
            'event_date' => ['label' => 'Event date', 'type' => 'datetime', 'sql' => 'events.starts_at', 'default' => false],
            'name' => ['label' => 'Name', 'type' => 'text', 'sql' => 'COALESCE(event_registrations.name, users.name)', 'search' => true],
            'email' => ['label' => 'Email', 'type' => 'text', 'sql' => 'COALESCE(event_registrations.email, users.email)', 'search' => true, 'default' => false],
            'phone' => ['label' => 'Mobile', 'type' => 'text', 'sql' => 'event_registrations.phone', 'search' => true, 'default' => false],
            'organisation' => ['label' => 'Organisation', 'type' => 'text', 'sql' => 'organisations.name', 'default' => count($scope->organisationIds) > 1],
            'people' => ['label' => 'People', 'type' => 'number', 'sql' => '1 + event_registrations.guests'],
            'checked_in' => ['label' => 'Came', 'type' => 'status', 'sql' => self::CAME_SQL, 'options' => self::CAME],
            'checked_in_at' => ['label' => 'Checked in at', 'type' => 'datetime', 'sql' => 'event_registrations.checked_in_at', 'default' => false],
            'reference' => ['label' => 'Order', 'type' => 'text', 'sql' => 'orders.reference', 'search' => true, 'default' => false],
            'status' => ['label' => 'Status', 'type' => 'status', 'sql' => 'event_registrations.status', 'options' => $this->statuses()],
            'amount' => ['label' => 'Amount', 'type' => 'money', 'sql' => 'COALESCE(orders.total, 0)'],
        ];
    }

    public function filters(ReportScope $scope): array
    {
        $filters = [
            'event' => ['label' => 'Event', 'all' => 'All events', 'sql' => 'events.uid', 'options' => DB::table('events')
                ->whereIn('organisation_id', $scope->organisationIds)->orderByDesc('starts_at')->limit(300)->get(['uid', 'title', 'starts_at'])
                ->mapWithKeys(fn ($e) => [$e->uid => $e->title.($e->starts_at ? ' · '.LocalTime::format($e->starts_at, LocalTime::style('date')) : '')])->all()],
            'status' => ['label' => 'Status', 'all' => 'All statuses', 'sql' => 'event_registrations.status', 'options' => EventRegistration::LABELS],
            'checked_in' => ['label' => 'Came', 'all' => 'Everyone', 'sql' => self::CAME_SQL, 'options' => array_map(fn ($c) => $c[0], self::CAME)],
        ];
        if (count($scope->organisationIds) > 1) {
            $filters['organisation'] = ['label' => 'Organisation', 'all' => 'All organisations', 'sql' => 'organisations.uid',
                'options' => DB::table('organisations')->whereIn('id', $scope->organisationIds)->orderBy('name')->pluck('name', 'uid')->all()];
        }

        return $filters;
    }

    public function quickFilters(): array
    {
        return [
            ['label' => 'Confirmed', 'set' => ['status' => EventRegistration::STATUS_REGISTERED]],
            ['label' => 'Checked in', 'set' => ['checked_in' => 'yes']],
        ];
    }

    public function totals(): array
    {
        $active = self::ACTIVE_SQL;

        return [
            'registrations' => ['label' => 'Registrations', 'type' => 'number', 'sql' => "COALESCE(SUM(CASE WHEN {$active} THEN 1 ELSE 0 END), 0)"],
            'people' => ['label' => 'People', 'type' => 'number', 'sql' => "COALESCE(SUM(CASE WHEN {$active} THEN 1 + event_registrations.guests ELSE 0 END), 0)"],
            'came' => ['label' => 'Checked in', 'type' => 'number', 'sql' => 'COUNT(event_registrations.checked_in_at)'],
            'cancelled' => ['label' => 'Cancelled', 'type' => 'number', 'sql' => "COALESCE(SUM(CASE WHEN {$active} THEN 0 ELSE 1 END), 0)"],
            'paid' => ['label' => 'Paid', 'type' => 'money', 'sql' => "COALESCE(SUM(CASE WHEN orders.status = 'paid' THEN orders.total ELSE 0 END), 0)"],
            'all' => ['label' => 'All', 'type' => 'number', 'sql' => 'COUNT(*)', 'hidden' => true],
        ];
    }

    public function cards(ReportScope $scope): array
    {
        [$upcoming, $people, $new] = (new EventNumbers)->numbers($scope);

        return [
            $upcoming + ['icon' => 'far fa-calendar'],
            $new + ['icon' => 'fas fa-ticket'],
            $people + ['icon' => 'fas fa-users', 'main' => true],
        ];
    }

    public function charts(): array
    {
        return [
            ['key' => 'time', 'title' => 'Registrations over time', 'type' => 'line', 'total' => 'registrations'],
            ['key' => 'status', 'title' => 'By status', 'type' => 'donut', 'total' => 'all', 'by' => 'event_registrations.status', 'options' => $this->statuses()],
            ['key' => 'event', 'title' => 'People by event', 'type' => 'bar', 'total' => 'people', 'by' => 'events.title'],
        ];
    }

    public function rowId(): ?string
    {
        return 'event_registrations.uid';
    }

    public function detailUrl(string $id): ?string
    {
        return Route::has('events.manage.registrations.summary') ? route('events.manage.registrations.summary', $id, false) : null;
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function statuses(): array
    {
        return collect(EventRegistration::LABELS)->map(fn (string $label, string $status) => [$label, self::TONES[$status] ?? 'off'])->all();
    }
}
