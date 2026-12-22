<?php

namespace Iquesters\Event\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Commerce\Services\DiscountCodes;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventProducts;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * An event's codes: free passes (speakers, sponsors, volunteers) and money
 * off, for its tickets. They are commerce discounts with a code, kept for the
 * event (ref_type / ref_id, as its ticket products are); commerce takes them
 * off the order.
 */
class EventCodes
{
    use Loggable;

    public const FREE = 'free';

    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    public const WHAT = [
        self::FREE => 'A free pass',
        self::PERCENT => 'Percent off',
        self::FIXED => 'An amount off each ticket',
    ];

    /** What the activity log shows of a code (not the code, nor its name: it may be a person's). */
    private const SHOWN = ['kind', 'value', 'max_uses', 'max_uses_per_user', 'valid_until', 'status'];

    public function __construct(private DiscountCodes $codes) {}

    /** Does the registration form ask for a code (there is one for its tickets)? */
    public function askedFor(Event $event, bool $admin = false): bool
    {
        return $this->codes->existFor(array_column(EventProducts::tickets($event, $admin), 'product'));
    }

    public function of(Event $event): Builder
    {
        return ProductDiscount::query()
            ->with('product:id,name')
            ->withCount('redemptions')
            ->whereNotNull('code')
            ->where('ref_type', EventProducts::REF_TYPE)
            ->where('ref_id', $event->id);
    }

    /** The event a code is for. */
    public function eventOf(ProductDiscount $code): ?Event
    {
        return $code->ref_type === EventProducts::REF_TYPE ? Event::query()->with('organisation')->find($code->ref_id) : null;
    }

    /** @param array $data validated by rules() */
    public function create(Event $event, array $data, int $by): ProductDiscount
    {
        $code = ProductDiscount::create($this->values($data) + [
            'organisation_id' => $event->organisation_id,
            'ref_type' => EventProducts::REF_TYPE,
            'ref_id' => $event->id,
            'product_id' => ($data['ticket'] ?? '') !== '' ? (int) $data['ticket'] : null,
            'code' => $data['code'],
            'status' => 'active',
            'created_by' => $by,
        ] + ['updated_by' => $by]);
        // Its uid, not the code itself: who reads it could use it.
        ActivityLog::record('event.code_created', $code, ['event' => $event->uid] + $code->only(self::SHOWN), (int) $event->organisation_id, $by);
        static::logInfo('Event code made', ['event' => $event->uid, 'discount' => $code->uid, 'by' => $by]);

        return $code;
    }

    /** The code itself and its ticket stay: people have it already. */
    public function change(ProductDiscount $code, array $data, int $by): ProductDiscount
    {
        $old = clone $code;
        $code->update($this->values($data) + ['status' => $data['status'] ?? $code->status, 'updated_by' => $by]);
        $changed = array_diff(array_keys($code->getChanges()), ['updated_at', 'updated_by']);
        $changes = [];
        foreach (array_intersect(self::SHOWN, $changed) as $field) {
            $changes[$field] = [$old->getAttribute($field), $code->getAttribute($field)];
        }
        EventActivity::changed('event.code_changed', $code, $changes, ['also_changed' => array_values(array_diff($changed, self::SHOWN)) ?: null], (int) $code->organisation_id, $by);
        static::logInfo('Event code changed', ['discount' => $code->uid, 'status' => $code->status, 'by' => $by]);

        return $code;
    }

    /** Validation of the form (event-code-add; event-code with $code). */
    public function rules(Event $event, ?ProductDiscount $code = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'what' => ['required', Rule::in(array_keys(self::WHAT))],
            'percent' => ['nullable', 'required_if:what,'.self::PERCENT, 'numeric', 'gt:0', 'max:100'],
            'amount' => ['nullable', 'required_if:what,'.self::FIXED, 'numeric', 'gt:0', 'max:9999999'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_uses_per_user' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'valid_until' => ['nullable', 'date'],
        ];
        if ($code) {
            return $rules + ['status' => ['required', Rule::in(['active', 'inactive'])]];
        }

        return $rules + [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('product_discounts', 'code')->where('organisation_id', $event->organisation_id)],
            'ticket' => ['nullable', Rule::in(array_map(fn ($t) => (string) $t['product']->id, $this->tickets($event)))],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => 'Use letters, numbers, - and _ only.',
            'code.unique' => 'This code is taken: choose another one.',
            '*.required_if' => 'This is needed.',
        ];
    }

    /** The tickets a code can be for, with the admin-only ones (bundles follow the tickets in them). */
    public function tickets(Event $event): array
    {
        return array_values(array_filter(EventProducts::tickets($event, true), fn ($t) => ! $t['bundle']));
    }

    /** A row of the codes table, and the values of its form. */
    public function row(ProductDiscount $code): array
    {
        $used = (int) ($code->redemptions_count ?? $code->redemptions()->count());
        $what = $this->what($code);

        return [
            'uid' => $code->uid,
            'name' => $code->name,
            'code' => $code->code,
            'what' => $what,
            'what_label' => $what === self::FREE ? 'Free pass' : ($what === self::PERCENT ? $code->describe() : '₹'.$this->number($code->value).' off'),
            'percent' => $what === self::PERCENT ? $this->number($code->value) : null,
            'amount' => $what === self::FIXED ? $this->number($code->value) : null,
            // "Annual Meet: Standard" is the ticket's name in commerce.
            'ticket_label' => $code->product ? (string) preg_replace('/^.*: /', '', $code->product->name) : 'All',
            'max_uses' => $code->max_uses,
            'max_uses_per_user' => $code->max_uses_per_user,
            'used' => $used,
            'used_label' => $code->max_uses ? "{$used} of {$code->max_uses}" : (string) $used,
            'valid_until' => LocalTime::toInput($code->valid_until),
            'until_label' => $code->valid_until ? LocalTime::show($code->valid_until, 'datetime') : null,
            'status' => $code->status,
            'status_label' => match (true) {
                $code->status !== 'active' => 'Off',
                $code->hasEnded() => 'Ended',
                $code->max_uses !== null && $used >= $code->max_uses => 'Used up',
                default => 'On',
            },
        ];
    }

    private function what(ProductDiscount $code): string
    {
        return $code->isFree() ? self::FREE : ($code->kind === ProductDiscount::KIND_PERCENT ? self::PERCENT : self::FIXED);
    }

    private function values(array $data): array
    {
        return [
            'name' => trim($data['name']),
            'kind' => $data['what'] === self::FIXED ? ProductDiscount::KIND_FIXED : ProductDiscount::KIND_PERCENT,
            'value' => match ($data['what']) {
                self::FREE => 100,
                self::PERCENT => $data['percent'],
                default => $data['amount'],
            },
            'max_uses' => $data['max_uses'] ?? null,
            'max_uses_per_user' => $data['max_uses_per_user'] ?? null,
            'valid_until' => LocalTime::fromInput($data['valid_until'] ?? null),
        ];
    }

    private function number(string|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
