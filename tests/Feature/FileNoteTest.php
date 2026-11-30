<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FileNoteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
    }

    public function test_a_quotation_note_uses_the_save_time_and_the_documents_and_activity_tabs_open(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $reader = $this->staff('read-only', $riviera);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Robin',
            'last_name' => 'Caller',
            'email' => 'robin.notes@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'documents']))
            ->assertOk()
            ->assertSee('Upload, view and manage documents for this quotation.');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']))
            ->assertOk()
            ->assertSee('Collapse repeated saves')
            ->assertSee('page 1 of 1')
            ->assertSee('Previous')
            ->assertSee('Next')
            ->assertSee('Quote started')
            ->assertSee('An agent started quotation '.$quotation->reference.'.');

        $this->freezeTime();

        $this->actingAs($reader)->post(route('quotations.notes.store', $quotation), [
            'body' => 'Reader should not write.',
        ])->assertForbidden();

        $this->actingAs($agent)->post(route('quotations.notes.store', $quotation), [
            'body' => 'Called the customer about the excess.',
            'recorded_at' => '1999-01-01 00:00:00',
        ])->assertRedirect();

        $note = $quotation->notes()->firstOrFail();
        $this->assertSame('Called the customer about the excess.', $note->body);
        $this->assertSame(now()->format('Y-m-d H:i:s'), $note->recorded_at?->timezone(config('app.timezone'))->format('Y-m-d H:i:s'));
        $this->assertNotSame('1999-01-01 00:00:00', $note->recorded_at?->format('Y-m-d H:i:s'));

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'notes']))
            ->assertOk()
            ->assertSee('Called the customer about the excess.')
            ->assertSee('Recorded '.uk_datetime($note->recorded_at))
            ->assertSee('Also create a follow-up task');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']))
            ->assertOk()
            ->assertSee('A note was added to this quotation.');
    }

    public function test_quotation_notes_page_five_at_a_time_and_filter_by_author_and_date(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $colleague = $this->staff('sales-agent', $riviera);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Robin',
            'last_name' => 'Notes',
            'email' => 'robin.pages@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();
        $oldest = $quotation->notes()->create(['user_id' => $agent->id, 'body' => 'Oldest saved note']);
        $oldest->forceFill(['recorded_at' => now()->subDays(3)->startOfDay()->addHours(12)])->save();

        foreach (range(1, 5) as $number) {
            $note = $quotation->notes()->create(['user_id' => $agent->id, 'body' => 'Later note '.$number]);
            $note->forceFill(['recorded_at' => now()->subMinutes(6 - $number)])->save();
        }

        $quotation->notes()->create(['user_id' => $colleague->id, 'body' => 'Colleague left this note']);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'notes']))
            ->assertOk()
            ->assertSee('Colleague left this note')
            ->assertSee('page 1 of 2')
            ->assertDontSee('Oldest saved note');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'notes', 'page' => 2]))
            ->assertOk()
            ->assertSee('Oldest saved note')
            ->assertSee('page 2 of 2')
            ->assertDontSee('Colleague left this note');

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'section' => 'notes',
            'author' => $colleague->id,
        ]))->assertOk()
            ->assertSee('Colleague left this note')
            ->assertDontSee('Later note 1');

        $day = now()->subDays(3)->toDateString();
        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'section' => 'notes',
            'noted_from' => $day,
            'noted_to' => $day,
        ]))->assertOk()
            ->assertSee('Oldest saved note')
            ->assertDontSee('Later note 1')
            ->assertDontSee('Colleague left this note');
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', $role)->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}
