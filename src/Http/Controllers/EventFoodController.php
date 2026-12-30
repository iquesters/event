<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Services\MealCounter;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * The food counter (duty "Food"), made for a phone:
 *   GET /events/crew/{uid}/food        scan a pass, give each person their food
 *   GET /events/crew/{uid}/food/data   given and booked now, by kind
 * It only reads. A scan is saved by MealScanRules, each person's food and Undo by MealServingRules.
 */
class EventFoodController extends Controller
{
    public function __construct(private MealCounter $meals) {}

    public function show(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);

        return view('event::crew.food', ['event' => $event, 'totals' => $this->meals->totals($event), 'mayUndo' => EventAccess::canManageEvent($request->user(), $event), 'tabs' => []]);
    }

    public function data(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success($this->meals->totals($this->event($request, $uid)))->header('Cache-Control', 'no-store');
    }

    /** An event with food where they do Food; anything else looks missing. */
    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventMeals::asked($event) && EventAccess::may($request->user(), $event, EventCrew::FOOD), 404);

        return $event;
    }
}
