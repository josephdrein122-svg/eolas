<?php

namespace App\Models;

use App\Enums\PolicyStatus;
use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\HasExternalReferences;
use App\Models\Concerns\RecordsActors;
use Database\Factories\InsurancePolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'brand_id', 'legal_entity_id', 'customer_id', 'quotation_id', 'product_id', 'insurer_id',
    'scheme_id', 'policy_number', 'status', 'inception_date', 'expiry_date', 'renewal_date',
    'currency', 'created_by', 'updated_by',
])]
class InsurancePolicy extends Model
{
    /** @use HasFactory<InsurancePolicyFactory> */
    use BelongsToBrand, HasExternalReferences, HasFactory, HasUlids, RecordsActors, SoftDeletes;

    protected $table = 'policies';

    protected function casts(): array
    {
        return [
            'status' => PolicyStatus::class,
            'inception_date' => 'date',
            'expiry_date' => 'date',
            'renewal_date' => 'date',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(PolicyVersion::class, 'policy_id')->orderByDesc('version_number');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PolicyTransaction::class, 'policy_id')->orderByDesc('effective_date');
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(Renewal::class, 'policy_id');
    }
}
