<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'customer_id', 'policy_id', 'quotation_id', 'insurer_matrix_entry_id',
    'insurer_scheme_document_id', 'source_version', 'uploaded_by', 'name', 'kind', 'reference', 'disk', 'path', 'mime', 'size', 'shared_on_portal',
])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use BelongsToBrand, HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'shared_on_portal' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
