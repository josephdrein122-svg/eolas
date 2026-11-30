<?php

namespace Tests\Feature;

use App\Mail\InsurerQuotationMail;
use App\Models\Brand;
use App\Models\CommunicationAuditEvent;
use App\Models\Document;
use App\Models\EmailMessage;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteRecipient;
use App\Models\InsurerShortlistItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class InsurerEmailSendTest extends TestCase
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
        $this->travelTo('2026-11-17 12:00:00');
        config([
            'mail.default' => 'array',
            'mail.from.address' => 'test-sender@eolas.test',
            'mail.from.name' => 'Eolas Test',
            'underwriters.outbound_email.authorised' => false,
        ]);
        Mail::purge('array');
    }

    public function test_opening_the_email_client_records_a_handoff_without_sending(): void
    {
        [$agent, $quotation, $allianz, $ers] = $this->prepared();
        $allianzItem = $this->item($agent, $quotation, $allianz);
        $ersItem = $this->item($agent, $quotation, $ers);
        $this->saveDraft($agent, $quotation, $allianzItem, 'quotes@allianz.example', 'Hope the family are well.');
        $this->saveDraft($agent, $quotation, $ersItem, 'quotes@ers.example', 'A separate note for ERS.');

        $this->actingAs($agent)->post(route('quotations.shortlist.draft.open', [$quotation, $allianzItem]))
            ->assertRedirect()
            ->assertSessionHas('mailto_url');

        $opened = EmailMessage::query()->where('insurer_shortlist_item_id', $allianzItem->id)->firstOrFail();
        $this->assertSame('opened_in_email_client', $opened->status);
        $this->assertNull($opened->sent_at);
        $this->assertNull($opened->provider_message_id);
        $this->assertSame(['quotes@allianz.example'], $opened->to_addresses);
        $this->assertSame('Hope the family are well.', $opened->body);
        $this->assertSame($agent->id, $opened->initiated_by);
        $this->assertSame(0, EmailMessage::query()->where('insurer_shortlist_item_id', $ersItem->id)->count());
        $this->assertTrue(CommunicationAuditEvent::query()->where('event', 'insurer_email_opened')->exists());

        $page = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']));
        $page->assertOk()
            ->assertSee('Opened in email client')
            ->assertSee('Hope the family are well.')
            ->assertSee('This does not confirm it was sent')
            ->assertDontSee('The mail service accepted');
        $this->assertSame(0, $this->messages()->count());

        $allianzItem->draft_body = str_repeat('A long personal note. ', 200);
        $allianzItem->save();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.open', [$quotation, $allianzItem]))
            ->assertRedirect()
            ->assertSessionHas('mailto_too_long');
        $follow = $this->actingAs($agent)->get(route('quotations.panel', [
            'quotation' => $quotation,
            'panel' => 'enquiries',
            'draft' => $allianzItem->id,
        ]));
        $follow->assertSee('It has not been shortened.')
            ->assertSee('Copy email')
            ->assertDontSee('mailto:', false);
        $this->assertSame(2, EmailMessage::query()->where('insurer_shortlist_item_id', $allianzItem->id)->count());
        $this->assertTrue(EmailMessage::query()->where('insurer_shortlist_item_id', $allianzItem->id)->where('status', 'sent')->doesntExist());
    }

    public function test_the_test_mailer_accepts_only_the_selected_quotation_copy(): void
    {
        config(['underwriters.outbound_email.authorised' => true]);
        [$agent, $quotation, $allianz, $ers] = $this->prepared();
        $allianzItem = $this->item($agent, $quotation, $allianz);
        $ersItem = $this->item($agent, $quotation, $ers);
        $copy = $this->storeFile($quotation, $allianz, 'documents/'.$quotation->brand_id.'/allianz-copy.pdf', 'VERSION-1');
        $this->storeFile($quotation, $ers, 'documents/'.$quotation->brand_id.'/ers-copy.pdf', 'ERS-ONLY');
        Storage::disk('local')->put('insurer-documents/'.$quotation->brand_id.'/source.pdf', 'VERSION-2');
        $this->saveDraft($agent, $quotation, $allianzItem, 'quotes@allianz.example', "Hope the family are well.\n<script>alert('x')</script>");
        $this->saveDraft($agent, $quotation, $ersItem, 'quotes@ers.example', 'A separate note for ERS.');

        $html = (new InsurerQuotationMail(
            'Subject',
            "Hope the family are well.\n<script>alert('x')</script>",
            'test-sender@eolas.test',
            'Eolas Test',
            ['quotes@allianz.example'],
            [],
            [],
        ))->render();
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString("<script>alert('x')</script>", $html);

        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $allianzItem]))
            ->assertRedirect()
            ->assertSessionHas('status', 'Test submitted. The application mailer recorded the email and did not deliver it.');

        $sent = EmailMessage::query()->where('insurer_shortlist_item_id', $allianzItem->id)->firstOrFail();
        $this->assertSame('test_submitted', $sent->status);
        $this->assertNotNull($sent->sent_at);
        $this->assertNotNull($sent->provider_message_id);
        $this->assertSame('test-sender@eolas.test', $sent->from_address);
        $this->assertSame(['quotes@allianz.example'], $sent->to_addresses);
        $this->assertSame(['casey.agent@example.com'], $sent->cc_addresses);
        $this->assertSame([$copy->id], $sent->document_ids);
        $this->assertSame('1', $sent->document_snapshot[0]['version']);
        $this->assertSame(0, EmailMessage::query()->where('insurer_shortlist_item_id', $ersItem->id)->where('status', 'test_submitted')->count());

        $email = $this->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame(['quotes@allianz.example'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertSame(['casey.agent@example.com'], array_map(fn ($address) => $address->getAddress(), $email->getCc()));
        $this->assertSame('test-sender@eolas.test', $email->getFrom()[0]->getAddress());
        $this->assertStringContainsString('Hope the family are well.', (string) $email->getTextBody());
        $this->assertStringNotContainsString('A separate note for ERS.', (string) $email->getTextBody());
        $this->assertCount(1, $email->getAttachments());
        $this->assertSame('Sports IPID (version 1).pdf', $email->getAttachments()[0]->getFilename());
        $this->assertStringContainsString('VERSION-1', $email->getAttachments()[0]->getBody());
        $this->assertStringNotContainsString('VERSION-2', $email->getAttachments()[0]->getBody());
        $this->assertStringNotContainsString('ERS-ONLY', $email->getAttachments()[0]->getBody());

        $history = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']));
        $history->assertSee('Test submitted')
            ->assertSee($sent->provider_message_id)
            ->assertSee('This mailer does not deliver email.')
            ->assertDontSee('The mail service accepted this message for submission.')
            ->assertSee('Sports IPID (version 1).pdf')
            ->assertSee('Hope the family are well.');

        $originalBody = $sent->body;
        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $allianzItem]), [
            'to' => 'quotes@allianz.example',
            'cc' => 'casey.agent@example.com',
            'subject' => 'Personal subject',
            'body' => 'Updated after the first submission.',
        ])->assertRedirect();
        $this->assertSame($originalBody, $sent->fresh()->body);

        $this->actingAs($agent)->post(route('quotations.shortlist.move', [$quotation, $allianzItem]), [
            'placement' => 'not_used',
            'removal_reason' => 'Asked for a referral first',
        ])->assertRedirect();
        $this->assertSame($originalBody, $sent->fresh()->body);
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries', 'shortlist' => 'unused']))
            ->assertSee('Test submitted')
            ->assertSee('Email draft retained for this insurer.');
    }

    public function test_failures_duplicates_and_foreign_files_do_not_count_as_sent(): void
    {
        config(['underwriters.outbound_email.authorised' => true]);
        [$agent, $quotation, $allianz] = $this->prepared();
        $item = $this->item($agent, $quotation, $allianz);
        $this->storeFile($quotation, $allianz, 'documents/'.$quotation->brand_id.'/allianz-copy.pdf', 'VERSION-1');
        $this->saveDraft($agent, $quotation, $item, 'quotes@allianz.example', 'Hope the family are well.');

        config(['underwriters.outbound_email.authorised' => false]);
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $item]))
            ->assertSessionHasErrors('send');
        $this->assertSame(0, EmailMessage::query()->count());
        $this->assertSame(0, $this->messages()->count());

        config(['underwriters.outbound_email.authorised' => true]);
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $item]))->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $item]))
            ->assertSessionHasErrors('send');
        $this->assertSame(1, EmailMessage::query()->where('status', 'test_submitted')->count());
        $this->assertSame(0, EmailMessage::query()->where('status', 'sent')->count());
        $this->assertSame(1, $this->messages()->count());

        $other = $this->quotation($agent, 'Other', 'Quote', 'other.send@example.com');
        $foreign = Document::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $other->id,
            'insurer_matrix_entry_id' => $allianz->id,
            'uploaded_by' => $agent->id,
            'name' => 'Foreign wording',
            'disk' => 'local',
            'path' => 'documents/'.$quotation->brand_id.'/foreign.pdf',
            'mime' => 'application/pdf',
            'size' => 8,
        ]);
        Storage::disk('local')->put($foreign->path, 'FOREIGN');
        $item->refresh();
        $item->draft_document_ids = array_values(array_unique([...$item->draft_document_ids, $foreign->id]));
        $item->draft_body = 'Changed so the duplicate check does not apply.';
        $item->save();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $item]))
            ->assertSessionHasErrors('send');
        $this->assertSame(1, EmailMessage::query()->where('status', 'test_submitted')->count());
        $this->assertSame(0, EmailMessage::query()->where('status', 'sent')->count());

        $missing = $this->storeFile($quotation, $allianz, 'documents/'.$quotation->brand_id.'/missing.pdf', 'GONE');
        Storage::disk('local')->delete($missing->path);
        $item->draft_document_ids = [$missing->id];
        $item->draft_body = 'The selected copy is missing.';
        $item->save();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $item]))
            ->assertSessionHasErrors('send');
        $this->assertSame(1, $this->messages()->count());

        Mail::purge('failing');
        Mail::extend('failing', fn () => new class implements TransportInterface
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException('The mail service timed out.');
            }

            public function __toString(): string
            {
                return 'failing';
            }
        });
        config([
            'mail.default' => 'failing',
            'mail.mailers.failing' => ['transport' => 'failing'],
            'underwriters.outbound_email.authorised' => true,
            'underwriters.outbound_email.safe_mailers' => ['array', 'log', 'failing'],
        ]);
        $this->travel(1)->seconds();
        $item->draft_document_ids = [];
        $item->draft_body = 'This attempt should fail.';
        $item->save();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft.send', [$quotation, $item]))
            ->assertSessionHasErrors('send');
        $failed = EmailMessage::query()->where('status', 'failed')->firstOrFail();
        $this->assertNull($failed->provider_message_id);
        $this->assertNull($failed->sent_at);
        $this->assertStringContainsString('timed out', (string) $failed->error);
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->assertSee('Failed');

        $this->actingAs($this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail()))
            ->post(route('quotations.shortlist.draft.send', [$quotation, $item]), [])
            ->assertNotFound();
        $this->actingAs($this->staff('renewals-agent', Brand::query()->where('code', 'HBR')->firstOrFail()))
            ->post(route('quotations.shortlist.draft.send', [$quotation, $item]), [])
            ->assertForbidden();
    }

    /**
     * @return array{0: User, 1: Quotation, 2: InsurerMatrixEntry, 3: InsurerMatrixEntry}
     */
    private function prepared(): array
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $allianz = $this->scheme($hbr, 'Allianz', 'hbr:private_car:allianz-send');
        $ers = $this->scheme($hbr, 'ERS', 'hbr:private_car:ers-send');
        $this->recipient($allianz, 'quotes@allianz.example');
        $this->recipient($ers, 'quotes@ers.example');
        $quotation = $this->quotation($agent, 'Alex', 'Sport', 'alex.send@example.com');

        return [$agent, $quotation, $allianz, $ers];
    }

    private function saveDraft(User $agent, Quotation $quotation, InsurerShortlistItem $item, string $to, string $body): void
    {
        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $item]), [
            'to' => $to,
            'cc' => 'casey.agent@example.com',
            'subject' => 'Personal subject',
            'body' => $body,
        ])->assertRedirect();
    }

    private function storeFile(Quotation $quotation, InsurerMatrixEntry $entry, string $path, string $contents): Document
    {
        Storage::disk('local')->put($path, $contents);

        return Document::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'insurer_matrix_entry_id' => $entry->id,
            'source_version' => '1',
            'uploaded_by' => $quotation->created_by,
            'name' => 'Sports IPID (version 1)',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => strlen($contents),
        ]);
    }

    private function messages(): Collection
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages();
    }

    private function quotation(User $agent, string $first, string $last, string $email): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
    }

    private function item(User $agent, Quotation $quotation, InsurerMatrixEntry $entry): InsurerShortlistItem
    {
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->assertOk();

        return InsurerShortlistItem::query()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_matrix_entry_id', $entry->id)
            ->firstOrFail();
    }

    private function scheme(Brand $brand, string $name, string $sourceKey): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => $name,
            'insurer_label' => $name,
            'source_key' => $sourceKey,
            'contact_emails' => 'workbook@'.$name.'.example',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
    }

    private function recipient(InsurerMatrixEntry $entry, string $email): void
    {
        InsurerQuoteRecipient::query()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'email' => $email,
            'status' => 'active',
        ]);
    }

    private function staff(string $role, Brand $brand, string $name = 'Test Agent'): User
    {
        $user = User::factory()->create([
            'name' => $name,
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
