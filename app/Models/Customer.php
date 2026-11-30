<?php

namespace App\Models;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\HasExternalReferences;
use App\Models\Concerns\RecordsActors;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'brand_id', 'legal_entity_id', 'type', 'reference', 'status', 'title',
    'first_name', 'middle_name', 'last_name', 'organisation_name', 'trading_name',
    'company_number', 'display_name', 'email', 'phone', 'mobile', 'date_of_birth',
    'preferred_contact', 'created_by', 'updated_by',
])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToBrand, HasExternalReferences, HasFactory, HasUlids, RecordsActors, SoftDeletes;

    protected $hidden = [
        'portal_password',
    ];

    protected function casts(): array
    {
        return [
            'type' => CustomerType::class,
            'status' => CustomerStatus::class,
            'date_of_birth' => 'date',
            'portal_password' => 'hashed',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CustomerNote::class)->orderByDesc('pinned')->orderByDesc('created_at');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    public function policies(): HasMany
    {
        return $this->hasMany(InsurancePolicy::class, 'customer_id');
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }

    public function insuredRisks(): HasMany
    {
        return $this->hasMany(InsuredRisk::class);
    }

    public function organisationLinks(): HasMany
    {
        return $this->hasMany(CustomerRelationship::class, 'organisation_id');
    }

    public function individualLinks(): HasMany
    {
        return $this->hasMany(CustomerRelationship::class, 'individual_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class)->orderByDesc('occurred_at');
    }

    public function communicationPreferences(): HasMany
    {
        return $this->hasMany(CustomerCommunicationPreference::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class);
    }

    public function initials(): string
    {
        $first = trim((string) $this->first_name);
        $last = trim((string) $this->last_name);

        if ($first !== '' && $last !== '') {
            return $this->nameLetter($first).$this->nameLetter($last);
        }

        $title = strtolower(rtrim(trim((string) $this->title), '.'));
        $honorifics = ['mr', 'mrs', 'ms', 'miss', 'dr', 'mx', 'prof', 'sir', 'lady', 'lord', 'rev'];
        $parts = array_values(array_filter(
            preg_split('/\s+/', trim((string) $this->display_name)) ?: [],
            function (string $part) use ($honorifics, $title): bool {
                $token = strtolower(rtrim($part, '.'));

                return $token !== '' && $token !== $title && ! in_array($token, $honorifics, true);
            },
        ));
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $letters .= $this->nameLetter($part);
        }

        return $letters;
    }

    private function nameLetter(string $name): string
    {
        return mb_strtoupper(mb_substr($name, 0, 1));
    }

    #[Scope]
    protected function search(Builder $query, string $term): void
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';

        $query->where(function (Builder $query) use ($like): void {
            $query->where('display_name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('reference', 'like', $like)
                ->orWhere('company_number', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('mobile', 'like', $like)
                ->orWhereHas('addresses', fn (Builder $addresses) => $addresses->where('postcode', 'like', $like));
        });
    }
}
