<?php

namespace App\Services\Underwriting;

use App\Models\Brand;
use App\Models\Insurer;
use App\Models\InsurerAppetiteRule;
use App\Models\InsurerMatrixAudit;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerMatrixNote;
use App\Models\LeadSourceGuide;
use Illuminate\Support\Facades\DB;

class InsurerMatrixImporter
{
    public function __construct(private InsurerMatrixCatalogue $catalogue) {}

    /**
     * @return array{created: int, skipped: int, linked: int, rules: int, notes: int, lead_sources: int}
     */
    public function import(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->first();

        if (! $brand instanceof Brand) {
            return ['created' => 0, 'skipped' => 0, 'linked' => 0, 'rules' => 0, 'notes' => 0, 'lead_sources' => 0];
        }

        $created = 0;
        $skipped = 0;
        $linked = 0;
        $rules = 0;

        DB::transaction(function () use ($brand, &$created, &$skipped, &$linked, &$rules): void {
            foreach ($this->catalogue->schemes() as $scheme) {
                $existing = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', $scheme['source_key'])->first();

                if ($existing instanceof InsurerMatrixEntry) {
                    if ($this->linkExisting($existing, $scheme['insurer_label'])) {
                        $linked++;
                    } else {
                        $skipped++;
                    }

                    continue;
                }

                $insurerId = $this->existingInsurerId($scheme['insurer_label']);
                $entry = InsurerMatrixEntry::withoutGlobalScopes()->create([
                    'brand_id' => $brand->id,
                    'insurer_id' => $insurerId,
                    'product_code' => 'private_car',
                    'name' => $scheme['name'],
                    'insurer_label' => $scheme['insurer_label'],
                    'scheme_label' => $scheme['scheme_label'],
                    'setup_instruction' => $scheme['setup_instruction'],
                    'contact_numbers' => $scheme['contact_numbers'],
                    'contact_emails' => $scheme['contact_emails'],
                    'contacts_restricted' => $scheme['contacts_restricted'],
                    'override_notes' => $scheme['override_notes'],
                    'processing' => $scheme['processing'],
                    'commission' => $scheme['commission'],
                    'benefits' => $scheme['benefits'],
                    'details' => $scheme['details'],
                    'review_notes' => $scheme['review_notes'],
                    'source_sheet' => $scheme['source_sheet'],
                    'source_column' => $scheme['source_column'],
                    'source_key' => $scheme['source_key'],
                    'review_status' => 'pending_review',
                    'status' => 'inactive',
                ]);

                foreach ($scheme['rules'] as $rule) {
                    InsurerAppetiteRule::withoutGlobalScopes()->create([
                        'brand_id' => $brand->id,
                        'insurer_matrix_entry_id' => $entry->id,
                        'product_code' => 'private_car',
                        'category' => $rule['category'],
                        'operator' => $rule['operator'],
                        'value' => $rule['value'],
                        'outcome' => $rule['outcome'],
                        'explanation' => $rule['explanation'],
                        'source_text' => $rule['source_text'],
                        'applies_when' => $rule['applies_when'],
                        'source_key' => $scheme['source_key'].':'.$rule['source_key'],
                        'review_status' => 'pending_review',
                        'status' => 'inactive',
                    ]);
                    $rules++;
                }

                InsurerMatrixAudit::withoutGlobalScopes()->create([
                    'brand_id' => $brand->id,
                    'insurer_matrix_entry_id' => $entry->id,
                    'action' => 'imported',
                    'summary' => 'Imported from '.$this->catalogue->workbook().'. Pending manager review and not active guidance.',
                    'after' => ['name' => $entry->name, 'rules' => count($scheme['rules'])],
                ]);
                $created++;
            }

            foreach ($this->catalogue->workbookNotes() as $note) {
                $exists = InsurerMatrixNote::withoutGlobalScopes()->where('source_key', $note['source_key'])->exists();

                if ($exists) {
                    $skipped++;

                    continue;
                }

                InsurerMatrixNote::withoutGlobalScopes()->create([
                    'brand_id' => $brand->id,
                    'body' => $note['body'],
                    'sensitive' => $note['sensitive'],
                    'review_status' => 'pending_review',
                    'source_key' => $note['source_key'],
                ]);
            }

            foreach ($this->catalogue->leadSources() as $source) {
                $key = 'hbr:lead-source:'.$source[1];
                $exists = LeadSourceGuide::withoutGlobalScopes()->where('source_key', $key)->exists();

                if ($exists) {
                    $skipped++;

                    continue;
                }

                LeadSourceGuide::withoutGlobalScopes()->create([
                    'brand_id' => $brand->id,
                    'source' => $source[0],
                    'ogi_code' => $source[1],
                    'agent_note' => $source[2],
                    'guidance' => $source[3],
                    'review_status' => 'pending_review',
                    'source_key' => $key,
                ]);
            }
        });

        return [
            'created' => $created,
            'skipped' => $skipped,
            'linked' => $linked,
            'rules' => $rules,
            'notes' => count($this->catalogue->workbookNotes()),
            'lead_sources' => count($this->catalogue->leadSources()),
        ];
    }

    private function linkExisting(InsurerMatrixEntry $entry, ?string $label): bool
    {
        if ($entry->insurer_id !== null) {
            return false;
        }

        $insurerId = $this->existingInsurerId($label);

        if ($insurerId === null) {
            return false;
        }

        $entry->insurer_id = $insurerId;
        $entry->save();
        InsurerMatrixAudit::withoutGlobalScopes()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'action' => 'linked',
            'summary' => 'Linked to an existing insurer record. No insurer was created and the appetite rules were left unchanged.',
            'after' => ['insurer_id' => $insurerId],
        ]);

        return true;
    }

    private function existingInsurerId(?string $label): ?string
    {
        if ($label === null || trim($label) === '') {
            return null;
        }

        $matches = Insurer::query()
            ->whereRaw('lower(name) = ?', [strtolower(trim($label))])
            ->get();

        if ($matches->count() !== 1) {
            return null;
        }

        return $matches->first()->id;
    }
}
