<?php

namespace App\Models;

use Database\Factories\CustomerRelationshipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organisation_id', 'individual_id', 'relationship_type', 'job_title', 'is_primary_contact', 'started_on', 'ended_on'])]
class CustomerRelationship extends Model
{
    /** @use HasFactory<CustomerRelationshipFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'is_primary_contact' => 'boolean',
            'started_on' => 'date',
            'ended_on' => 'date',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'organisation_id');
    }

    public function individual(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'individual_id');
    }
}
