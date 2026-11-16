<?php

namespace App\Models;

use App\Enums\CommunicationChannel;
use Database\Factories\CustomerCommunicationPreferenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['customer_id', 'channel', 'opted_in', 'lawful_basis', 'updated_by'])]
class CustomerCommunicationPreference extends Model
{
    /** @use HasFactory<CustomerCommunicationPreferenceFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'channel' => CommunicationChannel::class,
            'opted_in' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
