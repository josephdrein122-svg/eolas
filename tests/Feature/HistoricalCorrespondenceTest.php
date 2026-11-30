<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\HistoricalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use App\Models\ImportedEmailEvent;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use App\Services\EmailIntelligence\EmailFileParser;
use App\Services\Intelligence\UnderwriterMarketBrief;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class HistoricalCorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);

        Mail::fake();
        Http::preventStrayRequests();

        $this->folder = storage_path('framework/testing-mailbox');
        if (! is_dir($this->folder)) {
            mkdir($this->folder, 0777, true);
        }

        foreach (glob($this->folder.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        config([
            'eolas_ai.historical_mailbox' => $this->folder,
            'eolas_ai.historical_test_mode' => true,
        ]);
    }

    public function test_historical_mail_maps_senders_and_uses_only_offered_prices(): void
    {
        file_put_contents($this->folder.'/offer.eml', $this->message(
            'quotes@lv.com',
            'LV Brokers',
            '<offer-1@lv.com>',
            null,
            'Tue, 1 May 2018 10:00:00 +0100',
            'Private car quotation',
            'I can offer a premium of £980.00 for this footballer. Compulsory excess of £250.00.',
        ));
        file_put_contents($this->folder.'/revision.eml', $this->message(
            'quotes@lv.com',
            'LV Brokers',
            '<offer-2@lv.com>',
            '<offer-1@lv.com>',
            'Fri, 1 Jun 2018 10:00:00 +0100',
            'Revised premium',
            'I can offer a premium of £760.00 for this footballer.',
        ));
        file_put_contents($this->folder.'/target.eml', $this->message(
            'desk@rock-services.co.uk',
            'Rock Services',
            '<target-1@rock-services.co.uk>',
            null,
            'Tue, 1 May 2018 11:00:00 +0100',
            'Private car',
            'Would you be happy with £500.00?',
        ));
        file_put_contents($this->folder.'/decline.eml', $this->message(
            'quotes@markerstudy.com',
            'Markerstudy',
            '<decline-1@markerstudy.com>',
            null,
            'Tue, 1 May 2018 12:00:00 +0100',
            'Private car',
            'We are unable to quote for this private car.',
        ));
        file_put_contents($this->folder.'/mentioned.eml', $this->message(
            'agent@example.com',
            'Broker',
            '<mention-1@example.com>',
            null,
            'Tue, 1 May 2018 13:00:00 +0100',
            'Private car',
            'Please contact quotes@lv.com. I can offer a premium of £111.00.',
        ));
        file_put_contents($this->folder.'/forwarded.eml', $this->message(
            'quotes@lv.com',
            'LV Brokers',
            '<forward-1@lv.com>',
            null,
            'Tue, 1 May 2018 14:00:00 +0100',
            'Private car',
            "---------- Forwarded message ----------\nI can offer a premium of £400.00.",
        ));
        file_put_contents($this->folder.'/note.msg', 'not an email');

        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $reviewer = $this->staff('product-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);

        $this->actingAs($agent)->post(route('email-intelligence.mailbox'))->assertForbidden();
        $this->actingAs($reviewer)->post(route('email-intelligence.mailbox'))->assertRedirect();
        $this->actingAs($reviewer)->post(route('email-intelligence.mailbox'))->assertRedirect();

        $this->assertNull(UnderwriterOrganisation::query()->where('name', 'LV Brokers')->first());
        $this->assertNull(UnderwriterOrganisation::query()->where('name', 'Rock Services')->first());
        $this->assertNotNull(UnderwriterOrganisation::query()->where('name', 'ABC')->first());
        $this->assertNotNull(UnderwriterOrganisation::query()->where('name', 'Markerstudy')->first());

        $prices = HistoricalMarketResponse::query()->where('include_in_intelligence', true)->orderBy('premium')->get();
        $this->assertTrue($prices->contains(fn (HistoricalMarketResponse $response): bool => $response->premium !== null && (float) $response->premium === 760.0));
        $this->assertTrue($prices->contains(fn (HistoricalMarketResponse $response): bool => $response->premium !== null && (float) $response->premium === 980.0));
        $this->assertFalse($prices->contains(fn (HistoricalMarketResponse $response): bool => $response->premium !== null && (float) $response->premium === 500.0));
        $this->assertFalse($prices->contains(fn (HistoricalMarketResponse $response): bool => $response->premium !== null && (float) $response->premium === 111.0));
        $this->assertFalse($prices->contains(fn (HistoricalMarketResponse $response): bool => $response->premium !== null && (float) $response->premium === 400.0));
        $this->assertTrue($prices->contains(fn (HistoricalMarketResponse $response): bool => $response->outcome === 'declined' && $response->insurer_name === 'Markerstudy'));
        $this->assertSame(3, HistoricalMarketResponse::query()->where('include_in_intelligence', true)->count());

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Historical',
            'last_name' => 'Case',
            'email' => 'historical.case@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'historical.case@example.com'))->firstOrFail();
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data ?? [];
        $proposal['motor_risk']['values']['cover_type'] = 'comprehensive';
        $proposal['motor_risk']['values']['sporting_profession'] = 'Football';
        $version->proposal_data = $proposal;
        $version->save();

        $brief = app(UnderwriterMarketBrief::class)->forQuotation($quotation->refresh(), $agent);
        $this->assertTrue($brief['historical_test']);
        $this->assertFalse(collect($brief['rows'])->contains(fn (array $row): bool => $row['insurer'] === 'ABC'));
        $broadAbc = collect($brief['broad']['markets'] ?? [])->firstWhere('insurer', 'ABC');
        $this->assertNotNull($broadAbc);
        $this->assertNull($broadAbc['indicative']);
        $this->assertSame('Unverified historical observations — not a predicted premium.', $broadAbc['label']);
        $this->assertGreaterThan(0, (int) $broadAbc['quoted']);
        $abc = collect($brief['recommendations'])->firstWhere('insurer', 'ABC');
        $this->assertNotNull($abc);
        $this->assertSame(1, $abc['quoted']);
        $this->assertNull($abc['indicative']);
        $this->assertSame(760.0, $abc['provisional_low']);
        $this->assertSame(760.0, $abc['provisional_high']);
        $this->assertContains('Sporting profession matches', $abc['supports'][0]['factors']);
        $this->assertNull($abc['supports'][0]['evidence']);
        $this->assertTrue($abc['historical_test']);
        $this->assertSame('provisional', HistoricalMarketResponse::query()->where('premium', 760)->value('confirmation'));

        $reviewerBrief = app(UnderwriterMarketBrief::class)->forQuotation($quotation->refresh(), $reviewer);
        $reviewerAbc = collect($reviewerBrief['recommendations'])->firstWhere('insurer', 'ABC');
        $this->assertNotSame('', (string) $reviewerAbc['supports'][0]['evidence']);

        config(['eolas_ai.historical_test_mode' => false]);
        $production = app(UnderwriterMarketBrief::class)->forQuotation($quotation->refresh(), $agent);
        $this->assertFalse(collect($production['rows'])->contains(fn (array $row): bool => $row['insurer'] === 'ABC'));
        $this->assertFalse(collect($production['recommendations'])->contains(fn (array $row): bool => $row['insurer'] === 'ABC' && $row['quoted'] > 0));

        $parsed = app(EmailFileParser::class)->parseEml(<<<'EML'
From: Markerstudy <quotes@markerstudy.com>
Subject: Private car
Date: Tue, 1 May 2018 10:00:00 +0100
Message-ID: <nested@markerstudy.com>
MIME-Version: 1.0
Content-Type: multipart/mixed; boundary="----=_Part_Example"

------=_Part_Example
Content-Type: text/plain; charset=UTF-8

I can offer a premium of £640.00.

------=_Part_Example--
EML);
        $this->assertStringContainsString('£640.00', $parsed['body']);
        $legacy = app(EmailFileParser::class)->parseEml("From: Markerstudy <quotes@markerstudy.com>\nSubject: Private car\nDate: Tue, 1 May 2018 10:00:00 +0100\nMessage-ID: <legacy@markerstudy.com>\nContent-Type: text/plain; charset=windows-1252\nContent-Transfer-Encoding: quoted-printable\n\nI can offer a premium of =A3640.00.\n");
        $this->assertStringContainsString('£640.00', $legacy['body']);
        $this->assertStringNotContainsString('boundary', strtolower($parsed['body']));

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_a_reviewer_can_verify_edit_and_reject_an_extracted_quotation(): void
    {
        file_put_contents($this->folder.'/check.eml', $this->message(
            'quotes@lv.com',
            'LV Brokers',
            '<check-1@lv.com>',
            null,
            'Tue, 1 May 2018 10:00:00 +0100',
            'Private car quotation',
            "I can offer a premium of £760.00 for this footballer.\nVehicle: Fiat Panda\nAge: 34\n5 years NCB\nAnnual mileage: 8000\nComprehensive cover\nBusiness use: no\nClaims: no\nConvictions: no\nDriving experience: 10 years\nPostcode: SW1A 1AA\nExclusions: racing",
        ));

        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $reviewer = $this->staff('product-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($reviewer)->post(route('email-intelligence.mailbox'))->assertRedirect();

        $response = HistoricalMarketResponse::query()->where('premium', 760)->firstOrFail();
        $this->assertSame('provisional', $response->confirmation);
        $this->assertSame('Fiat Panda', $response->quote?->risk['vehicle'] ?? null);

        $this->actingAs($agent)->post(route('email-intelligence.observations.verify', $response))->assertForbidden();
        $this->actingAs($reviewer)->get(route('email-intelligence.index', ['section' => 'quotations', 'observation' => $response->id]))
            ->assertOk()
            ->assertSee('Provisional evidence')
            ->assertSee('Fiat Panda')
            ->assertSee('Verify quotation');

        $this->actingAs($reviewer)->post(route('email-intelligence.observations.edit', $response), [
            'premium' => '770.00',
            'outcome' => 'quoted',
            'sporting_profession' => 'Football',
        ])->assertRedirect();
        $this->assertSame('770.00', HistoricalMarketResponse::query()->findOrFail($response->id)->premium);
        $this->assertTrue(ImportedEmailEvent::query()->where('event', 'observation_edited')->exists());

        $this->actingAs($reviewer)->post(route('email-intelligence.observations.verify', $response))->assertRedirect();
        $this->assertSame('verified', $response->refresh()->confirmation);

        $this->actingAs($reviewer)->post(route('email-intelligence.observations.reject', $response))->assertSessionHasErrors('observation');
        $this->assertTrue($response->refresh()->include_in_intelligence);
    }

    public function test_a_text_pdf_premium_stays_provisional_and_a_scan_is_flagged(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj << /Length 44 >> stream\nBT (Annual premium £880.00) Tj ET\nendstream\nendobj\ntrailer <<>>\n%%EOF";
        $encoded = chunk_split(base64_encode($pdf));
        file_put_contents($this->folder.'/pdf.eml', "From: Markerstudy <quotes@markerstudy.com>\nTo: agent@example.com\nDate: Tue, 1 May 2018 10:00:00 +0100\nMessage-ID: <pdf-1@markerstudy.com>\nSubject: Private car quotation\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=\"----=_Part_Pdf\"\n\n------=_Part_Pdf\nContent-Type: text/plain; charset=UTF-8\n\nPlease see the attached quotation.\n\n------=_Part_Pdf\nContent-Type: application/pdf; name=\"quotation.pdf\"\nContent-Transfer-Encoding: base64\nContent-Disposition: attachment; filename=\"quotation.pdf\"\n\n{$encoded}\n------=_Part_Pdf--\n");

        $scan = "%PDF-1.4\n1 0 obj << /Subtype /Image >> endobj\ntrailer <<>>\n%%EOF";
        file_put_contents($this->folder.'/scan.eml', "From: ERS <quotes@ers.com>\nTo: agent@example.com\nDate: Tue, 1 May 2018 11:00:00 +0100\nMessage-ID: <scan-1@ers.com>\nSubject: Private car\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=\"----=_Part_Scan\"\n\n------=_Part_Scan\nContent-Type: text/plain; charset=UTF-8\n\nThe schedule is attached.\n\n------=_Part_Scan\nContent-Type: application/pdf; name=\"scan.pdf\"\nContent-Transfer-Encoding: base64\nContent-Disposition: attachment; filename=\"scan.pdf\"\n\n".chunk_split(base64_encode($scan))."\n------=_Part_Scan--\n");

        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $reviewer = $this->staff('product-manager', $brand);
        $this->actingAs($reviewer)->post(route('email-intelligence.mailbox'))->assertRedirect();

        $priced = HistoricalMarketResponse::query()->where('premium', 880)->first();
        $this->assertNotNull($priced);
        $this->assertSame('provisional', $priced->confirmation);
        $this->assertSame('annual', $priced->source_evidence[0]['kind'] ?? null);
        $this->assertSame(1, $priced->source_evidence[0]['page'] ?? null);

        $scanned = HistoricalMarketResponse::query()->where('insurer_name', 'ERS')->first();
        $this->assertNotNull($scanned);
        $this->assertTrue(collect($scanned->source_evidence)->contains(fn (array $item): bool => ($item['scanned'] ?? false) === true));
        $this->assertNull($scanned->premium);

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_an_indicative_premium_needs_five_verified_comparable_quotations(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Comparable',
            'last_name' => 'Case',
            'email' => 'comparable.case@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'comparable.case@example.com'))->firstOrFail();
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data ?? [];
        $proposal['motor_risk']['values']['cover_type'] = 'comprehensive';
        $proposal['motor_risk']['values']['sporting_profession'] = 'Football';
        $version->proposal_data = $proposal;
        $version->save();

        foreach ([400, 500, 600, 700, 800] as $index => $premium) {
            $this->storedResponse($brand->id, $premium, 'verified', $index);
        }

        $this->storedResponse($brand->id, 5000, 'provisional', 9);
        $brief = app(UnderwriterMarketBrief::class)->forQuotation($quotation->refresh(), $agent);
        $abc = collect($brief['recommendations'])->firstWhere('insurer', 'ABC');
        $this->assertSame(5, $abc['verified_comparable']);
        $this->assertSame(600.0, $abc['indicative']);
        $this->assertSame(5000.0, $abc['provisional_low']);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'analysis' => 'comparable']))
            ->assertOk()
            ->assertSee('Recommended underwriters to approach')
            ->assertSee('Indicative premium from verified comparable cases')
            ->assertSee('Add an underwriter contact')
            ->assertSee('Source is available to a reviewer')
            ->assertDontSee('quotes@lv.com');
    }

    private function storedResponse(string $brandId, int $premium, string $confirmation, int $index): void
    {
        $email = ImportedEmail::query()->create([
            'brand_id' => $brandId,
            'external_message_id' => 'comparable-'.$premium.'-'.$index,
            'direction' => 'inbound',
            'sender_email' => 'quotes@lv.com',
            'recipients' => ['agent@example.com'],
            'subject' => 'Stored terms',
            'body' => 'Stored underwriter terms.',
            'attachments' => [],
            'import_source' => 'mailbox',
            'sent_at' => now(),
        ]);
        $quote = HistoricalMarketQuote::query()->create([
            'brand_id' => $brandId,
            'evidence_key' => $email->id,
            'product_code' => 'private_car',
            'risk' => ['sporting_profession' => 'Football', 'cover_type' => 'comprehensive'],
            'placement_outcome' => 'unknown',
        ]);
        HistoricalMarketResponse::query()->create([
            'brand_id' => $brandId,
            'historical_market_quote_id' => $quote->id,
            'imported_email_id' => $email->id,
            'sequence' => 1,
            'outcome' => 'quoted',
            'insurer_name' => 'ABC',
            'premium' => $premium,
            'cover_type' => 'comprehensive',
            'quoted_on' => now()->toDateString(),
            'include_in_intelligence' => true,
            'confirmation' => $confirmation,
        ]);
    }

    private function message(string $email, string $name, string $id, ?string $reply, string $date, string $subject, string $body): string
    {
        $replyHeader = $reply === null ? '' : "In-Reply-To: {$reply}\n";

        return "From: {$name} <{$email}>\nTo: agent@example.com\nDate: {$date}\nMessage-ID: {$id}\n{$replyHeader}Subject: {$subject}\nContent-Type: text/plain; charset=UTF-8\n\n{$body}\n";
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
