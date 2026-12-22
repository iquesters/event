<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A field of a registration's person that another module asks (e.g. member_details.summary). */
class EventRegistrationPersonMeta extends Model
{
    protected $table = 'event_registration_person_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $attributes = ['status' => 'active'];

    public function person(): BelongsTo
    {
        return $this->belongsTo(EventRegistrationPerson::class, 'ref_parent');
    }
}
