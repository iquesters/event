<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Support\Uid;

/**
 * One of a paid event's tickets: its commerce product (what is sold) and how the event offers
 * it (who it's for, in person or online, admins only, its early bird, its seats). Support\EventProducts
 * makes and reads them.
 */
class EventTicket extends Model
{
    protected $table = 'event_tickets';

    protected $fillable = [
        'uid', 'event_id', 'product_id', 'name', 'price', 'quantity_limit', 'includes', 'ticket_for', 'attend',
        'admin_only', 'early_price', 'early_until', 'early_first', 'early_label', 'zone', 'sort',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'price' => 'float',
        'quantity_limit' => 'integer',
        'admin_only' => 'boolean',
        'early_price' => 'float',
        'early_until' => 'immutable_datetime',
        'early_first' => 'integer',
        'sort' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $ticket) => $ticket->uid ??= Uid::make());
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * As the code reads a ticket: product_id, name, price, limit, includes, for, attend,
     * admin_only, early (label, price, until, first; null: none), zone, sort.
     */
    public function toRow(): array
    {
        return [
            'product_id' => (int) $this->product_id,
            'name' => (string) $this->name,
            'price' => (float) $this->price,
            'limit' => $this->quantity_limit,
            'includes' => $this->includes,
            'for' => $this->ticket_for ?: 'everyone',
            'attend' => $this->attend ?: 'both',
            'admin_only' => (bool) $this->admin_only,
            'early' => $this->early_price === null ? null : [
                'label' => $this->early_label ?: 'Early bird',
                'price' => (float) $this->early_price,
                'until' => $this->early_until?->utc()->format('Y-m-d\TH:i:s\Z'),
                'first' => $this->early_first,
            ],
            'zone' => $this->zone,
            'sort' => (int) $this->sort,
        ];
    }

    /** The columns for a ticket row as EventProducts::sync() makes it. */
    public static function columns(array $row): array
    {
        $early = is_array($row['early'] ?? null) ? $row['early'] : null;

        return [
            'product_id' => (int) $row['product_id'],
            'name' => (string) $row['name'],
            'price' => round((float) $row['price'], 2),
            'quantity_limit' => $row['limit'] ?? null,
            'includes' => $row['includes'] ?? null,
            'ticket_for' => $row['for'] ?? 'everyone',
            'attend' => $row['attend'] ?? 'both',
            'admin_only' => (bool) ($row['admin_only'] ?? false),
            'early_price' => $early ? round((float) $early['price'], 2) : null,
            'early_until' => $early && ! empty($early['until']) ? \Carbon\CarbonImmutable::parse((string) $early['until'], 'UTC')->utc() : null,
            'early_first' => $early && (int) ($early['first'] ?? 0) > 0 ? (int) $early['first'] : null,
            'early_label' => $early ? ($early['label'] ?? null) : null,
            'zone' => $row['zone'] ?? null,
            'sort' => (int) ($row['sort'] ?? 0),
        ];
    }
}
