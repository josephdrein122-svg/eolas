<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AddressLookupTest extends TestCase
{
    public function test_address_lookup_stays_off_until_it_is_configured(): void
    {
        config([
            'integrations.providers.getaddress.enabled' => false,
            'integrations.providers.getaddress.api_key' => '',
        ]);

        $this->postJson(route('addresses.suggestions'), ['postcode' => 'BN1 3AA'])
            ->assertOk()
            ->assertJsonPath('called', false)
            ->assertJsonPath('suggestions', [])
            ->assertJsonPath('message', 'Address lookup is not configured. Enter the address manually.');

        Http::assertNothingSent();
    }

    public function test_a_postcode_search_and_selection_populate_the_address(): void
    {
        config([
            'integrations.providers.getaddress.enabled' => true,
            'integrations.providers.getaddress.api_key' => 'server-key',
            'integrations.providers.getaddress.autocomplete_url' => 'https://address.test/autocomplete',
            'integrations.providers.getaddress.retrieve_url' => 'https://address.test/get',
        ]);
        Http::fake([
            'https://address.test/autocomplete/*' => Http::response([
                'suggestions' => [
                    ['id' => 'address-1', 'address' => '1 Station Road, Brighton, BN1 3AA'],
                ],
                'fallback' => ['provider' => 'google_places', 'key' => 'browser-secret'],
            ]),
            'https://address.test/get/*' => Http::response([
                'line_1' => '1 "Station" Road',
                'line_2' => '',
                'town_or_city' => 'Brighton',
                'postcode' => 'BN1 3AA',
            ]),
        ]);

        $this->postJson(route('addresses.suggestions'), ['postcode' => 'bn1 3aa'])
            ->assertOk()
            ->assertJsonPath('suggestions.0.id', 'address-1')
            ->assertJsonPath('suggestions.0.address', '1 Station Road, Brighton, BN1 3AA')
            ->assertDontSee('browser-secret')
            ->assertDontSee('server-key');

        $this->postJson(route('addresses.retrieve'), ['id' => 'address-1'])
            ->assertOk()
            ->assertJsonPath('address.line_1', '1 Station Road')
            ->assertJsonPath('address.line_2', null)
            ->assertJsonPath('address.town', 'Brighton')
            ->assertJsonPath('address.postcode', 'BN1 3AA')
            ->assertDontSee('server-key');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api-key=server-key'));
        $this->postJson(route('addresses.retrieve'), ['id' => 'bad id'])
            ->assertOk()
            ->assertJsonPath('called', false)
            ->assertJsonPath('message', 'That address could not be retrieved. Enter the address manually.');
    }

    public function test_a_locality_is_used_as_address_line_2_when_line_2_is_empty(): void
    {
        config([
            'integrations.providers.getaddress.enabled' => true,
            'integrations.providers.getaddress.api_key' => 'server-key',
            'integrations.providers.getaddress.retrieve_url' => 'https://address.test/get',
        ]);
        Http::fake([
            'https://address.test/get/*' => Http::response([
                'line_1' => 'Flat 2',
                'line_2' => '',
                'line_3' => 'Harbour View',
                'locality' => 'Brighton',
                'town_or_city' => 'Brighton',
                'postcode' => 'BN1 3AA',
            ]),
        ]);

        $this->postJson(route('addresses.retrieve'), ['id' => 'address-2'])
            ->assertOk()
            ->assertJsonPath('address.line_1', 'Flat 2')
            ->assertJsonPath('address.line_2', 'Harbour View')
            ->assertJsonPath('address.town', 'Brighton');
    }

    public function test_an_address_authentication_failure_does_not_return_the_provider_body(): void
    {
        config([
            'integrations.providers.getaddress.enabled' => true,
            'integrations.providers.getaddress.api_key' => 'server-key',
            'integrations.providers.getaddress.autocomplete_url' => 'https://address.test/autocomplete',
        ]);
        Http::fake([
            'https://address.test/autocomplete/*' => Http::response(['message' => 'rejected server-key'], 401),
        ]);

        $this->postJson(route('addresses.suggestions'), ['postcode' => 'BN1 3AA'])
            ->assertOk()
            ->assertJsonPath('message', 'Address lookup was rejected. Enter the address manually.')
            ->assertDontSee('server-key');
    }

    public function test_an_address_lookup_failure_keeps_manual_entry_available(): void
    {
        config([
            'integrations.providers.getaddress.enabled' => true,
            'integrations.providers.getaddress.api_key' => 'server-key',
            'integrations.providers.getaddress.autocomplete_url' => 'https://address.test/autocomplete',
            'integrations.providers.getaddress.retrieve_url' => 'https://address.test/get',
        ]);
        Http::fake([
            'https://address.test/autocomplete/*' => Http::response(['suggestions' => []], 200),
        ]);

        $this->postJson(route('addresses.suggestions'), ['postcode' => 'ZZ99 9ZZ'])
            ->assertOk()
            ->assertJsonPath('suggestions', [])
            ->assertJsonPath('message', 'No addresses were found for that postcode. Enter the address manually.');
    }

    public function test_a_failed_address_request_asks_for_manual_entry(): void
    {
        config([
            'integrations.providers.getaddress.enabled' => true,
            'integrations.providers.getaddress.api_key' => 'server-key',
            'integrations.providers.getaddress.autocomplete_url' => 'https://address.test/autocomplete',
        ]);
        Http::fake([
            '*autocomplete*' => function () {
                throw new ConnectionException('timed out');
            },
        ]);

        $this->postJson(route('addresses.suggestions'), ['postcode' => 'BN1 3AA'])
            ->assertOk()
            ->assertJsonPath('message', 'Address lookup could not be reached. Enter the address manually.');
    }

    public function test_ideal_postcodes_is_used_when_it_is_enabled(): void
    {
        config([
            'integrations.providers.ideal_postcodes.enabled' => true,
            'integrations.providers.ideal_postcodes.api_key' => 'server-key',
            'integrations.providers.ideal_postcodes.autocomplete_url' => 'https://ideal.test/addresses',
            'integrations.providers.getaddress.enabled' => true,
            'integrations.providers.getaddress.api_key' => 'getaddress-key',
        ]);
        Http::fake([
            'https://ideal.test/addresses?*' => Http::response([
                'code' => 2000,
                'result' => [
                    'hits' => [
                        ['id' => 'paf_1', 'suggestion' => '1 Station Road, Brighton, BN1 3AA'],
                    ],
                ],
            ]),
            'https://ideal.test/addresses/paf_1/gbr*' => Http::response([
                'code' => 2000,
                'result' => [
                    'line_1' => '1 Station Road',
                    'line_2' => '',
                    'post_town' => 'Brighton',
                    'postcode' => 'BN1 3AA',
                ],
            ]),
        ]);

        $this->postJson(route('addresses.suggestions'), ['postcode' => 'BN1 3AA'])
            ->assertOk()
            ->assertJsonPath('suggestions.0.id', 'paf_1')
            ->assertJsonPath('suggestions.0.address', '1 Station Road, Brighton, BN1 3AA')
            ->assertDontSee('server-key')
            ->assertDontSee('getaddress-key');

        $this->postJson(route('addresses.retrieve'), ['id' => 'paf_1'])
            ->assertOk()
            ->assertJsonPath('address.line_1', '1 Station Road')
            ->assertJsonPath('address.town', 'Brighton')
            ->assertJsonPath('address.postcode', 'BN1 3AA')
            ->assertDontSee('server-key');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'ideal.test') && str_contains($request->url(), 'api_key=server-key'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'getaddress'));
    }
}
