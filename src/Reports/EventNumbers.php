<?php

namespace Iquesters\Event\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\ReportScope;

/** The event dashboard's numbers: what is coming up, who is coming, and who came. */
class EventNumbers implements DashboardNumbers
{
    public function module(): string
    {
        return 'event';
    }

    public function reportKey(): ?string
    {
        return 'registrations';
    }

    public function numbers(ReportScope $scope): array
    {
        $month = Carbon::now($scope->timezone)->startOfMonth()->utc();
        $registrations = fn () => DB::table('event_registrations')
            ->join('events', 'events.id', '=', 'event_registrations.event_id')
            ->whereIn('events.organisation_id', $scope->organisationIds);
        $upcoming = fn ($query) => $query->where('events.status', Event::STATUS_PUBLISHED)
            ->where(fn ($q) => $q->where('events.starts_at', '>=', now())->orWhere('events.ends_at', '>=', now()));

        return [
            ['label' => 'Upcoming events', 'value' => $upcoming(DB::table('events')->whereIn('events.organisation_id', $scope->organisationIds))->count(), 'type' => 'number', 'note' => 'Published'],
            ['label' => 'People expected', 'value' => (int) $upcoming($registrations())->where('event_registrations.status', EventRegistration::STATUS_REGISTERED)->sum(DB::raw('1 + event_registrations.guests')), 'type' => 'number', 'note' => 'Confirmed, at upcoming events'],
            ['label' => 'New registrations', 'value' => $registrations()->whereIn('event_registrations.status', EventRegistration::ACTIVE_STATUSES)->where('event_registrations.created_at', '>=', $month)->count(), 'type' => 'number', 'note' => 'This month'],
            ['label' => 'Checked in', 'value' => $registrations()->where('event_registrations.checked_in_at', '>=', $month)->count(), 'type' => 'number', 'note' => 'Registrations, this month'],
        ];
    }
}
