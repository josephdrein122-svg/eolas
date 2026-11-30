<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBrand;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'insurer_matrix_entry_id', 'product_code', 'category', 'name', 'version',
    'effective_on', 'effective_until', 'excerpt', 'status', 'uploaded_by', 'original_name', 'disk', 'path', 'mime', 'size',
])]
class InsurerSchemeDocument extends Model
{
    use BelongsToBrand, HasUlids;

    /**
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'wording' => 'Policy wording',
        'ipid' => 'IPID',
        'terms' => 'Terms and conditions',
        'statement_of_fact' => 'Statement of Fact template',
        'other' => 'Other',
    ];

    protected function casts(): array
    {
        return [
            'effective_on' => 'date',
            'effective_until' => 'date',
            'status' => RecordStatus::class,
        ];
    }

    public function covers(CarbonInterface $on): bool
    {
        $day = $on->copy()->startOfDay();

        if ($this->effective_on !== null && $this->effective_on->copy()->startOfDay()->gt($day)) {
            return false;
        }

        return $this->effective_until === null || $this->effective_until->copy()->startOfDay()->gte($day);
    }

    public function windowLabel(): string
    {
        $from = $this->effective_on?->format('d/m/Y') ?? 'No start date';
        $until = $this->effective_until?->format('d/m/Y') ?? 'still valid';

        return $from.' to '.$until;
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }
}
