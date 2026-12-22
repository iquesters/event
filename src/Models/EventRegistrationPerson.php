<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * One person of a paid registration (position 0: the person registering, then their guests):
 * who they are, their ticket, meal and seat. Fields another module asks of them (membership
 * details, e.g. the school they completed) are their metas: member_details.summary,
 * member_input.school_year …
 */
class EventRegistrationPerson extends Model
{
    use HasMetas;

    /** The person's values that are columns (as the code reads a person: toPerson()). */
    public const COLUMNS = ['role', 'name', 'email', 'phone', 'gender', 'meal', 'attend_mode', 'age_group', 'relation', 'member',
        'ticket_id', 'ticket', 'ticket_product_id', 'with_membership', 'meal_price', 'seat', 'seat_label', 'gate'];

    /** Left out of a person when empty (code asks whether they are there). */
    private const ONLY_WHEN_SET = ['attend_mode', 'ticket', 'ticket_product_id', 'meal_price', 'seat', 'seat_label', 'gate'];

    /** Worked out while registering, never kept. */
    public const PASSING = ['seat_key', 'seat_zone', 'seat_category', 'ticket_zone'];

    protected $table = 'event_registration_people';

    protected $fillable = ['registration_id', 'position', ...self::COLUMNS];

    protected $casts = [
        'position' => 'integer',
        'member' => 'boolean',
        'ticket_id' => 'integer',
        'ticket_product_id' => 'integer',
        'with_membership' => 'boolean',
        'meal_price' => 'float',
    ];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventRegistrationPersonMeta::class, 'ref_parent');
    }

    /** As the code reads a person: their columns, with member_details and member_input from their metas. */
    public function toPerson(): array
    {
        $person = ['member_details' => [], 'member_input' => []];
        foreach (self::COLUMNS as $column) {
            $value = $this->getAttribute($column);
            if ($value !== null || ! in_array($column, self::ONLY_WHEN_SET, true)) {
                $person[$column] = $value;
            }
        }
        $metas = $this->metas->filter(fn (EventRegistrationPersonMeta $meta) => $meta->status === 'active')->pluck('meta_value', 'meta_key')->all();

        return array_replace_recursive($person, Arr::undot($metas));
    }

    /**
     * The columns and metas of a person as the code makes one.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function split(array $person, int $position): array
    {
        $person = array_diff_key($person, array_flip(self::PASSING));
        $columns = ['position' => $position];
        foreach (self::COLUMNS as $column) {
            $columns[$column] = $person[$column] ?? null;
        }
        $columns['role'] = $columns['role'] ?: ($position === 0 ? 'registrant' : 'guest');
        $columns['name'] = (string) $columns['name'];
        $columns['age_group'] = $columns['age_group'] === 'child' ? 'child' : 'adult';
        $columns['member'] = (bool) $columns['member'];
        $columns['with_membership'] = (bool) $columns['with_membership'];
        $metas = [];
        foreach (Arr::dot(array_diff_key($person, array_flip(self::COLUMNS))) as $key => $value) {
            if ($value !== null && $value !== [] && ! is_object($value)) {
                $metas[(string) $key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        return [$columns, $metas];
    }
}
