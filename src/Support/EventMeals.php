<?php

namespace Iquesters\Event\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Commerce\Models\Product;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;

/**
 * Food at an event, chosen by the organiser on the event's edit page:
 *
 * - off: nobody is asked (a new event starts so);
 * - included: everyone coming in person says veg or non-veg, nothing to pay;
 * - paid: one price for a meal, veg or non-veg. Required (everyone coming takes one) or
 *   optional ("No meal"). It is its own line of the order, next to the person's ticket. A free
 *   event with a paid meal has a ticket at ₹0 to go with it. Once paid, veg and non-veg may be
 *   switched, a meal not added or removed (EventRegistrationEditor).
 *
 * A free event has no form for each guest: it asks how many veg and how many non-veg meals.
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
        $here = ['field' => 'location_type', 'equals' => ['in_person', 'hybrid']];
        $paid = ['field' => 'meal_mode', 'equals' => self::PAID];

        return [
            ['id' => 'food', 'type' => 'section', 'label' => 'Food', 'description' => 'For people coming in person: each one chooses veg or non-veg.', 'step' => 'registration', 'showWhen' => $here],
            ['id' => 'meal_mode', 'showWhen' => $here, 'label' => 'Is there food?', 'type' => 'radio', 'default' => self::OFF,
                'options' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(self::MODES), self::MODES)],
            ['id' => 'meal_price', 'showWhen' => $paid, 'label' => 'Price of a meal, ₹', 'type' => 'number', 'required' => true, 'min' => 1, 'step' => '0.01', 'placeholder' => 'e.g. 150',
                'helperText' => 'One price for veg and non-veg. '.EventWords::t('In a free event people get a ticket at ₹0 and pay for the meal.')],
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
            'description' => 'Veg or non-veg',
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

    /** Each person's question on the paid form; null when there is none. An admin may always say "No meal" to a paid one. */
    public static function field(Event $event, bool $admin = false): ?array
    {
        $meal = self::of($event);
        if ($meal['mode'] === self::OFF) {
            return null;
        }
        $options = array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(EventRegistration::MEALS), EventRegistration::MEALS);
        $field = ['id' => 'meal', 'label' => 'Meal', 'type' => 'radio', 'required' => true, 'options' => $options];
        if ($meal['mode'] === self::PAID) {
            $field['label'] = 'Meal ('.self::money($meal['price']).')';
            if (! $meal['required'] || $admin) {
                $field['options'][] = ['value' => self::NONE, 'label' => 'No meal'];
            }
        }

        return $field;
    }

    /** Correcting a registration: veg or non-veg; a paid meal is neither added nor removed there. */
    public static function editField(Event $event): ?array
    {
        $field = self::field($event, true);
        if ($field && self::isPaid($event)) {
            $field['helperText'] = 'Veg and non-veg can be switched. A paid meal can\'t be added or removed here.';
        }

        return $field;
    }

    /** The values the question takes (validation). */
    public static function values(Event $event, bool $admin = false): array
    {
        return array_column(self::field($event, $admin)['options'] ?? [], 'value');
    }

    /** A person's answer as kept: "veg", "non_veg", or null (not asked, not coming in person, no meal). */
    public static function answer(Event $event, mixed $meal, bool $inPerson): ?string
    {
        return $inPerson && self::asked($event) && is_string($meal) && isset(EventRegistration::MEALS[$meal]) ? $meal : null;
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

        return [
            ['id' => 'veg', 'label' => 'How many veg meals?', 'type' => 'number', 'min' => 0, 'max' => EventRegistration::MAX_GUESTS + 1],
            ['id' => 'non_veg', 'label' => 'How many non-veg meals?', 'type' => 'number', 'min' => 0, 'max' => EventRegistration::MAX_GUESTS + 1,
                'helperText' => $event->isHybrid() ? 'One for each of you coming in person.' : 'One for each of you, with the veg ones.'],
        ];
    }

    public static function countRules(): array
    {
        $count = ['nullable', 'integer', 'min:0', 'max:'.(EventRegistration::MAX_GUESTS + 1)];

        return ['veg' => $count, 'non_veg' => $count];
    }

    /**
     * A free registration's meals: one for each person ("In person and online": at most, as some join online).
     *
     * @return array{veg: int, non_veg: int}
     *
     * @throws ValidationException under "veg"
     */
    public static function counts(Event $event, array $input, int $people): array
    {
        if (! self::asked($event)) {
            return ['veg' => 0, 'non_veg' => 0];
        }
        $counts = ['veg' => max(0, (int) ($input['veg'] ?? 0)), 'non_veg' => max(0, (int) ($input['non_veg'] ?? 0))];
        $meals = array_sum($counts);
        if ($meals > $people || ($meals < $people && ! $event->isHybrid())) {
            throw ValidationException::withMessages(['veg' => $people === 1
                ? 'Choose one meal for you: 1 veg or 1 non-veg.'
                : "You are {$people} people: the veg and non-veg meals together should be ".($event->isHybrid() ? "{$people} at most." : "{$people}.")]);
        }

        return $counts;
    }

    // ---- What people see ----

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
            'note' => 'Veg or non-veg'.($paid ? ($meal['required'] ? ', for everyone coming in person' : ', if you want one') : ''),
        ];
    }

    /** Were meals chosen in this registration, or are they asked? (the attendee list) */
    public static function shown(Event $event, ?EventRegistration $registration = null): bool
    {
        return self::asked($event) || ($registration && ((int) $registration->veg + (int) $registration->non_veg) > 0);
    }

    public static function money(float $amount): string
    {
        return '₹'.rtrim(rtrim(number_format($amount, 2), '0'), '.');
    }
}
