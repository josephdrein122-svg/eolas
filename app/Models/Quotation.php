<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\PurchaseStatus;
use App\Enums\QuoteStatus;
use App\Enums\QuoteWorkflowState;
use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\HasExternalReferences;
use App\Models\Concerns\RecordsActors;
use Database\Factories\QuotationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'brand_id', 'legal_entity_id', 'customer_id', 'product_id', 'product_version_id',
    'branch_id', 'reference', 'status', 'workflow_state', 'source', 'purchase_status', 'payment_status',
    'sales_channel', 'source_website', 'inception_date', 'expiry_date',
    'currency', 'created_by', 'updated_by', 'current_step', 'resume_token_hash', 'resume_expires_at',
])]
class Quotation extends Model
{
    /** @use HasFactory<QuotationFactory> */
    use BelongsToBrand, HasExternalReferences, HasFactory, HasUlids, RecordsActors, SoftDeletes;

    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'workflow_state' => QuoteWorkflowState::class,
            'purchase_status' => PurchaseStatus::class,
            'payment_status' => PaymentStatus::class,
            'inception_date' => 'date',
            'expiry_date' => 'date',
            'resume_expires_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productVersion(): BelongsTo
    {
        return $this->belongsTo(ProductVersion::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(QuoteVersion::class)->orderByDesc('version_number');
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(QuoteVersion::class)->latestOfMany('version_number');
    }

    public function policy(): HasOne
    {
        return $this->hasOne(InsurancePolicy::class, 'quotation_id');
    }

    public function underwriterSubmissions(): HasMany
    {
        return $this->hasMany(UnderwriterSubmission::class);
    }

    public function externalMarketQuotes(): HasMany
    {
        return $this->hasMany(ExternalMarketQuote::class)->orderBy('slot');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function quotationSummaries(): HasMany
    {
        return $this->hasMany(QuotationSummary::class);
    }

    public function selections(): HasMany
    {
        return $this->hasMany(InsurerQuoteSelection::class);
    }

    public function currentSelection(): HasOne
    {
        return $this->hasOne(InsurerQuoteSelection::class)->whereNull('superseded_at')->latestOfMany('selected_at');
    }

    public function handoffs(): HasMany
    {
        return $this->hasMany(QuoteHandoff::class);
    }

    public function currentHandoff(): HasOne
    {
        return $this->hasOne(QuoteHandoff::class)->whereNull('superseded_at')->latestOfMany('occurred_at');
    }

    public function workflowLabel(): string
    {
        return $this->workflow_state?->label() ?? $this->status->label();
    }
}
