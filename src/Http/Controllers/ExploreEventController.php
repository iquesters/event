<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Support\PublicEvents;

/**
 * /explore/events: the events home page anyone may open, without signing in (who sees
 * what: Support\PublicEvents). Built for a site with not many events, so no categories:
 *   - Featured: the next few upcoming events, as big banners;
 *   - This week, From your communities, Communities to join, Past events: rows of cards,
 *     each shown only when it has something;
 *   - All events: the grid with the search and filters, "Load more".
 * Everything is in the HTML first (search engines, shared links); searching, the filters and
 * "Load more" then use the same API as the apps (/api/event/v1/public/events).
 */
class ExploreEventController extends Controller
{
    /** How many go in the banner and in each row. */
    private const FEATURED = 5;

    private const ROW = 10;

    public function index(Request $request): View
    {
        $viewer = $request->user();
        // Unknown filter values are ignored, not refused: an old or mistyped link still shows events.
        $filters = array_filter([
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100) ?: null,
            'when' => in_array($request->query('when'), PublicEvents::WHEN, true) ? $request->query('when') : null,
            'mode' => in_array($request->query('mode'), PublicEvents::MODES, true) ? $request->query('mode') : null,
            'price' => in_array($request->query('price'), PublicEvents::PRICES, true) ? $request->query('price') : null,
        ]);
        $page = PublicEvents::page($viewer, $filters);
        $row = fn (array $f, int $n = self::ROW) => PublicEvents::page($viewer, $f, 1, $n)->items();

        // The rows sit above the grid only on the plain page: with a search or a filter in the
        // address, the person came for the grid.
        $home = $filters === [];
        $featured = $home ? $row(['when' => 'upcoming'], self::FEATURED) : [];
        // Events with a cover make the better banner: those first, then by date.
        usort($featured, fn ($a, $b) => (int) empty($a['cover_url']) <=> (int) empty($b['cover_url']));

        return view('event::public.index', [
            'featured' => $featured,
            'week' => $home ? $row(['when' => 'week']) : [],
            'mine' => $home && $viewer ? $row(['when' => 'upcoming', 'mine' => true]) : [],
            'past' => $home ? $row(['when' => 'past'], 8) : [],
            'communities' => $home ? $this->communities($viewer) : [],
            'cards' => $page->items(),
            'total' => $page->total(),
            'hasMore' => $page->hasMorePages(),
            'filters' => $filters,
            'apiUrl' => route('api.event.v1.public.events.index'),
        ]);
    }

    /** The organisation module's public list of communities, when it is installed. */
    private function communities(?object $viewer): array
    {
        $list = 'Iquesters\Organisation\Support\PublicOrganisations';

        return class_exists($list) ? $list::page($viewer, [], 1, self::ROW)->items() : [];
    }
}
