<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Role;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\HtmlString;
use Tests\TestCase;

class WalletHistoryEscapingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_wallet_history_renders_stored_name_as_literal_text(): void
    {
        $admin = Role::namespace( Role::ADMIN )->users()->firstOrFail();
        $this->actingAs( $admin, 'web' );
        $this->withoutVite();

        $group = new CustomerGroup;
        $group->name = 'Wallet test group';
        $group->author_id = $admin->id;
        $group->save();

        // Both HTML-looking text and Vue interpolation must remain literal.
        $firstName = 'Alice <b data-wallet-marker="probe">A&B</b>';
        $lastName = '{{ 7 * 7 }} </title><span data-wallet-marker="probe">name</span>';
        $fullName = $firstName . ' ' . $lastName;
        $customer = Customer::factory()->create( [
            'group_id' => $group->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ] );
        $this->assertSame( $firstName, $customer->fresh()->first_name );
        $this->assertSame( $lastName, $customer->fresh()->last_name );

        foreach ( ['', '/create'] as $suffix ) {
            $response = $this->get( '/dashboard/customers/' . $customer->id . '/account-history' . $suffix )->assertOk();
            $response->assertSee( $fullName );
            $response->assertDontSee( '<b data-wallet-marker="probe">', false );
            $response->assertDontSee( '<span data-wallet-marker="probe">', false );

            $dom = new DOMDocument;
            $dom->loadHTML( $response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
            $xpath = new DOMXPath( $dom );
            $this->assertSame( 0, $xpath->query( '//*[@data-wallet-marker]' )->length );

            $heading = $xpath->query( '//*[contains(@class,"page-inner-header")]//h3' )->item( 0 );
            $description = $xpath->query( '//*[contains(@class,"page-inner-header")]//p' )->item( 0 );
            $this->assertNotNull( $heading );
            $this->assertNotNull( $description );
            $this->assertStringContainsString( $fullName, $heading->textContent );
            $this->assertStringContainsString( $fullName, $description->textContent );
            $this->assertSame( 1, $xpath->query( 'ancestor-or-self::*[@v-pre]', $heading )->length );
            $this->assertSame( 1, $xpath->query( 'ancestor-or-self::*[@v-pre]', $description )->length );
            $this->assertStringContainsString( $fullName, $xpath->query( '//title' )->item( 0 )->textContent );
        }

        $ordinary = Customer::factory()->create( [
            'group_id' => $group->id,
            'first_name' => 'Marie',
            'last_name' => "O'Connor & Co.",
        ] );
        $this->get( '/dashboard/customers/' . $ordinary->id . '/account-history' )
            ->assertOk()->assertSeeText( "Marie O'Connor & Co." );

        // Modules can explicitly mark their own trusted heading markup as an HtmlString.
        $trusted = view( 'common.dashboard.title', [
            'title' => new HtmlString( '<strong>Trusted heading</strong>' ),
        ] )->render();
        $this->assertStringContainsString( '<strong>Trusted heading</strong>', $trusted );

        $this->getJson( '/api/customers/' . $customer->id . '/account-history' )->assertOk();
        $this->assertSame( $firstName, $customer->fresh()->first_name );
        $this->assertSame( $lastName, $customer->fresh()->last_name );

        $this->actingAs( User::findOrFail( $ordinary->id ), 'web' )
            ->getJson( '/dashboard/customers/' . $customer->id . '/account-history' )
            ->assertForbidden();
    }
}
