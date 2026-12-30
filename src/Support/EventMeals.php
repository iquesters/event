<?php

namespace Iquesters\Event\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Commerce\Models\Product;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRegistrationPerson;
use Iquesters\Foundation\Support\MasterList;

/**
 * Food at an event, chosen by the organiser on the event's edit page:
 *
 * - off: nobody is asked (a new event starts so);
 * - included: everyone coming in person chooses their meal, nothing to pay;
 * - paid: one price for a meal of any kind. Required (everyone coming takes one) or
 *   optional ("No meal"). It is its own line of the order, next to the person's ticket. A free
 *   event with a paid meal has a ticket at ₹0 to go with it. Once paid, the kind may be
 *   switched, a meal not added or removed (EventRegistrationEditor).
 *
 * The kinds of meal (veg, non-veg …) are the master data list "meal": a super admin adds, renames
 * or hides one. A free event has no form for each guest: it asks how many of each kind.
 * Online people are never asked.
 *
 * The event's columns meal_mode, meal_price, meal_required, meal_product_id. An event from before
 * this setting (meal_mode empty): a paid one is "included" (it always asked), a free one "off".
 */
final class EventMeals
{
    public const OFF = 'off';

    public const INCLUDED = 'included';

    public const PAID = 'paid';

    public const MODES = [
        self::OFF => 'No food',
        self::INCLUDED => 'Food is included',
        self::PAID => 'People pay for their meal',
    ];

    /** On the forms: no meal, where a paid one is optional. */
    public const NONE = 'none';

    /** The meal product's ref_type: its own, so that an event's codes (free passes) are for its tickets only. */
    public const REF_TYPE = 'event_meal';

    /** What the order line says it is (its meta "what"). */
    public const LINE = 'meal';

    /**
     * What the organiser chose, as it applies now.
     *
     * @return array{mode: string, price: float, required: bool, product_id: ?int}
     */
    public static function of(Event $event): array
    {
        $chosen = self::chosen($event);
        if ($event->isOnline()) {
            $chosen['mode'] = self::OFF;
        }

        return $chosen;
    }

    /** @return array{mode: string, price: float, required: bool, product_id: ?int} */
    private static function chosen(Event $event): array
    {
        return [
            'mode' => isset(self::MODES[$event->meal_mode ?? '']) ? $event->meal_mode : ($event->is_paid ? self::INCLUDED : self::OFF),
            'price' => round((float) ($event->meal_price ?? 0), 2),
            'required' => (bool) $event->meal_required,
            'product_id' => ! empty($event->meal_product_id) ? (int) $event->meal_product_id : null,
        ];
    }

    /** Are people asked about food? */
    public static function asked(Event $event): bool
    {
        return self::of($event)['mode'] !== self::OFF;
    }

    public static function isPaid(Event $event): bool
    {
        return self::of($event)['mode'] === self::PAID;
    }

    // ---- The event's edit page ----

    /** @return list<array<string, mixed>> */
    public static function settingsFields(): array
    {
        // Coming in person, and booked here (on another website, food is theirs).
        $here = [['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], BookingLink::HERE];
        $paid = ['field' => 'meal_mode', 'equals' => self::PAID];

        return [
            ['id' => 'food', 'type' => 'section', 'label' => 'Food', 'description' => 'For people coming in person: each one chooses their meal.', 'step' => 'registration', 'showWhen' => $here],
            ['id' => 'meal_mode', 'showWhen' => $here, 'label' => 'Is there food?', 'type' => 'radio', 'default' => self::OFF,
                'options' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(self::MODES), self::MODES)],
            ['id' => 'meal_price', 'showWhen' => $paid, 'label' => 'Price of a meal, ₹', 'type' => 'number', 'required' => true, 'min' => 1, 'step' => '0.01', 'placeholder' => 'e.g. 150',
                'helperText' => 'One price for every kind of meal. '.EventWords::t('In a free event people get a ticket at ₹0 and pay for the meal.')],
            ['id' => 'meal_required', 'showWhen' => $paid, 'label' => 'Everyone coming must take a meal', 'type' => 'checkbox', 'helperText' => 'Leave it unticked to let each person choose "No meal".'],
        ];
    }

    public static function settingsRules(): array
    {
        return [
            'meal_mode' => ['nullable', Rule::in(array_keys(self::MODES))],
            'meal_price' => ['nullable', 'required_if:meal_mode,'.self::PAID, 'numeric', 'min:1', 'max:100000'],
            'meal_required' => ['nullable', 'boolean'],
        ];
    }

    /** The edit page's values. */
    public static function settingsRow(Event $event): array
    {
        $chosen = self::chosen($event);

        return [
            'meal_mode' => $chosen['mode'],
            'meal_price' => $chosen['price'] > 0 ? $chosen['price'] : null,
            'meal_required' => $chosen['required'],
        ];
    }

    /**
     * The event's columns to save from the edit page. Not paid: the price and "everyone must
     * take one" stay as they were (for when it is paid again); the product made earlier stays.
     *
     * @return array{meal_mode: string, meal_price?: float, meal_required?: bool}
     */
    public static function fromInput(array $data): array
    {
        $mode = ($data['location_type'] ?? null) === Event::LOCATION_ONLINE ? self::OFF : ($data['meal_mode'] ?? self::OFF);

        return ['meal_mode' => $mode] + ($mode === self::PAID ? [
            'meal_price' => round((float) $data['meal_price'], 2),
            'meal_required' => filter_var($data['meal_required'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ] : []);
    }

    /** After saving the event: its meal in commerce, made, updated, or taken off sale. */
    public static function sync(Event $event, ?int $by = null): void
    {
        $meal = self::of($event);
        $product = $meal['product_id'] ? Product::query()->whereKey($meal['product_id'])->where('organisation_id', $event->organisation_id)->first() : null;
        if ($meal['mode'] !== self::PAID || ! $event->is_paid) {
            $product?->update(['status' => Product::STATUS_INACTIVE]);

            return;
        }
        $values = [
            'name' => "{$event->title}: Meal",
            'price' => $meal['price'],
            'organisation_id' => $event->organisation_id,
            'currency' => 'INR',
            'kind' => Product::KIND_VIRTUAL,
            'type' => 'other',
            'visibility' => Product::VISIBILITY_PUBLIC,
            'status' => Product::STATUS_ACTIVE,
            'description' => mb_substr(self::kindsInWords(), 0, 250),
            // On sale as long as the tickets are.
            'sale_until' => $event->registration_closes_at ?? $event->starts_at,
            'validity' => Product::VALIDITY_FIXED,
            'valid_from' => $event->localStart()->toDateString(),
            'valid_until' => ($event->localEnd() ?? $event->localStart())->toDateString(),
            'updated_by' => $by,
        ];
        if ($product) {
            $product->update($values);

            return;
        }
        $product = Product::create($values + ['ref_type' => self::REF_TYPE, 'ref_id' => $event->id, 'created_by' => $by]);
        $event->forceFill(['meal_product_id' => (int) $product->id])->saveQuietly();
    }

    // ---- The registration forms ----

    /** The kinds of meal offered now, in the super admin's order; every one hidden: the first ones, so that a form always has an answer. @return array<string, string> */
    public static function kinds(): array
    {
        return MasterList::choices(EventRegistration::MEAL_LIST, [self::NONE]) ?: EventRegistration::MEALS;
    }

    /** The mark in front of a meal, as on food packets: green ("veg", also Jain), red ("non_veg"); null: the kind's key doesn't say. */
    public static function mark(string $kind): ?string
    {
        return match (true) {
            (bool) preg_match('/non[^a-z]*veg/i', $kind) => 'non_veg',
            (bool) preg_match('/veg|jain/i', $kind) => 'veg',
            default => null,
        };
    }

    /** "Veg or Non-veg", "Veg, Non-veg or Jain". */
    public static function kindsInWords(): string
    {
        $kinds = array_values(self::kinds());
        $last = array_pop($kinds);

        return $kinds === [] ? $last : implode(', ', $kinds).' or '.$last;
    }

    /** Each person's question on the paid form; null when there is none. An admin may always say "No meal" to a paid one. */
    public static function field(Event $event, bool $admin = false): ?array
    {
        $meal = self::of($event);
        if ($meal['mode'] === self::OFF) {
            return null;
        }
        $options = array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_map('strval', array_keys(self::kinds())), array_values(self::kinds()));
        $field = ['id' => 'meal', 'label' => 'Meal', 'type' => 'radio', 'required' => true, 'options' => $options];
        if ($meal['mode'] === self::PAID) {
            $field['label'] = 'Meal ('.self::money($meal['price']).')';
            if (! $meal['required'] || $admin) {
                $field['options'][] = ['value' => self::NONE, 'label' => 'No meal'];
            }
        }

        return $field;
    }

    /** Correcting a registration: another kind, also one hidden since that someone here has; a paid meal is neither added nor removed there. */
    public static function editField(Event $event): ?array
    {
        $field = self::field($event, true);
        if (! $field) {
            return null;
        }
        $had = EventRegistrationPerson::query()->whereIn('registration_id', $event->registrations()->select('id'))
            ->whereNotNull('meal')->distinct()->pluck('meal')->diff(array_column($field['options'], 'value'))
            ->map(fn ($kind) => ['value' => (string) $kind, 'label' => EventRegistration::mealLabel($kind)])->values()->all();
        array_splice($field['options'], count(self::kinds()), 0, $had);
        if (self::isPaid($event)) {
            $field['helperText'] = 'The kind of meal can be changed. A paid meal can\'t be added or removed here.';
        }

        return $field;
    }

    /** The values the question takes (validation). */
    public static function values(Event $event, bool $admin = false): array
    {
        return array_column(self::field($event, $admin)['options'] ?? [], 'value');
    }

    /** A person's answer as kept: the kind's key, or null (not asked, not coming in person, no meal). $had: the kind they have, kept also when hidden since. */
    public static function answer(Event $event, mixed $meal, bool $inPerson, ?string $had = null): ?string
    {
        return $inPerson && self::asked($event) && is_string($meal) && $meal !== '' && ($meal === $had || isset(self::kinds()[$meal])) ? $meal : null;
    }

    /** The paid meal's product, or null when meals aren't paid. */
    public static function product(Event $event): ?Product
    {
        $meal = self::of($event);
        if ($meal['mode'] !== self::PAID) {
            return null;
        }
        $product = $meal['product_id'] ? Product::query()->whereKey($meal['product_id'])->where('organisation_id', $event->organisation_id)->first() : null;
        if (! $product) {
            throw new \DomainException('The meal of this event can\'t be bought right now. Please contact the organisers.');
        }

        return $product;
    }

    /** A free event's questions: how many of each. */
    public static function countFields(Event $event): array
    {
        if (! self::asked($event)) {
            return [];
        }

        $fields = [];
        foreach (self::kinds() as $kind => $label) {
            $fields[] = ['id' => self::countId((string) $kind), 'label' => "How many meals: {$label}", 'type' => 'number', 'min' => 0, 'max' => EventRegistration::MAX_GUESTS + 1];
        }
        $fields[count($fields) - 1]['helperText'] = $event->isHybrid() ? 'One meal for each of you coming in person.' : 'One meal for each of you, all kinds together.';

        return $fields;
    }

    /** The field asking how many of this kind (a key may hold spaces or dots, a field's name may not). */
    public static function countId(string $kind): string
    {
        return 'meal_count_'.preg_replace('/[^A-Za-z0-9_]+/', '_', $kind);
    }

    public static function countRules(): array
    {
        $count = ['nullable', 'integer', 'min:0', 'max:'.(EventRegistration::MAX_GUESTS + 1)];

        return array_fill_keys(array_map(fn ($kind) => self::countId((string) $kind), array_keys(self::kinds())), $count);
    }

    /**
     * A free registration's meals: one for each person ("In person and online": at most, as some join online).
     *
     * @return array<string, int> kind => how many
     *
     * @throws ValidationException under the first kind's field
     */
    public static function counts(Event $event, array $input, int $people): array
    {
        if (! self::asked($event)) {
            return [];
        }
        $counts = [];
        foreach (array_keys(self::kinds()) as $kind) {
            $counts[(string) $kind] = max(0, (int) ($input[self::countId((string) $kind)] ?? 0));
        }
        $meals = array_sum($counts);
        if ($meals > $people || ($meals < $people && ! $event->isHybrid())) {
            throw ValidationException::withMessages([self::countId((string) array_key_first($counts)) => $people === 1
                ? 'Choose one meal for you.'
                : "You are {$people} people: the meals together should be ".($event->isHybrid() ? "{$people} at most." : "{$people}.")]);
        }

        return $counts;
    }

    /** How many of each kind these people take. @param array<int, array<string, mixed>> $people @return array<string, int> */
    public static function countOf(array $people): array
    {
        return array_count_values(array_values(array_filter(array_column($people, 'meal'), fn ($meal) => is_string($meal) && $meal !== '')));
    }

    // ---- What people see ----

    /** "2 Veg · 1 Jain"; none: "No meals". @param array<string, int> $counts */
    public static function countsInWords(array $counts): string
    {
        $words = [];
        foreach (array_filter($counts) as $kind => $n) {
            $words[] = $n.' '.EventRegistration::mealLabel((string) $kind);
        }

        return $words === [] ? 'No meals' : implode(' · ', $words);
    }

    /**
     * Together, for the caterer: every kind offered now (also 0) and any other that was taken.
     *
     * @param  iterable<EventRegistration>  $registrations
     * @return array<string, int>
     */
    public static function totals(iterable $registrations): array
    {
        $totals = array_fill_keys(array_keys(self::kinds()), 0);
        foreach ($registrations as $registration) {
            foreach ($registration->meals() as $kind => $n) {
                $totals[$kind] = ($totals[$kind] ?? 0) + $n;
            }
        }

        return $totals;
    }

    /**
     * For the event page: a line next to the tickets; null when there is no food.
     *
     * @return array{mode: string, price: float, required: bool, label: string, note: string}|null
     */
    public static function describe(Event $event): ?array
    {
        $meal = self::of($event);
        if ($meal['mode'] === self::OFF) {
            return null;
        }
        $paid = $meal['mode'] === self::PAID;

        return [
            'mode' => $meal['mode'],
            'price' => $paid ? $meal['price'] : 0.0,
            'required' => $paid && $meal['required'],
            'label' => $paid ? 'Meal' : 'Food included',
            'note' => self::kindsInWords().($paid ? ($meal['required'] ? ', for everyone coming in person' : ', if you want one') : ''),
        ];
    }

    /** Were meals chosen in this registration, or are they asked? (the attendee list) */
    public static function shown(Event $event, ?EventRegistration $registration = null): bool
    {
        return self::asked($event) || ($registration && $registration->meals() !== []);
    }

    public static function money(float $amount): string
    {
        return '₹'.rtrim(rtrim(number_format($amount, 2), '0'), '.');
    }
}
