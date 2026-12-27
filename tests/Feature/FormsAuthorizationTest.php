<?php

namespace Tests\Feature;

use App\Models\Option;
use App\Models\Role;
use App\Models\User;
use App\Models\UserAttribute;
use App\Services\SettingsPage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use TorMorten\Eventy\Facades\Events;

final class FormsAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_cashiers_can_load_shipping_form_but_cannot_save_global_options(): void
    {
        $this->authenticateRole( Role::STORECASHIER );

        $payload = [ 'forms_authorization_probe' => 'changed' ];

        $this->getJson( '/api/forms/ns.pos-addresses' )->assertOk();
        $this->postJson( '/api/forms/ns.pos-addresses', $payload )->assertForbidden();
        $this->postJson( '/api/forms/ns.procurement', $payload )->assertForbidden();
        $this->getJson( '/api/forms/ns.procurement' )->assertForbidden();

        $this->assertDatabaseMissing( ( new Option )->getTable(), [ 'key' => 'forms_authorization_probe' ] );
    }

    public function test_store_administrator_can_read_procurement_but_not_write_global_options(): void
    {
        $this->authenticateRole( Role::STOREADMIN );

        $this->getJson( '/api/forms/ns.procurement' )->assertOk();
        $this->postJson( '/api/forms/ns.procurement', [ 'forms_authorization_probe' => 'changed' ] )->assertForbidden();
        $this->postJson( '/api/forms/ns.pos-addresses', [ 'forms_authorization_probe' => 'changed' ] )->assertForbidden();

        $this->assertDatabaseMissing( ( new Option )->getTable(), [ 'key' => 'forms_authorization_probe' ] );
    }

    public function test_generic_form_requires_options_permission_and_persists_only_declared_fields(): void
    {
        Events::addFilter( 'ns.forms', function ( $form, $resource ) {
            if ( $resource !== 'ns.test-options-form' ) {
                return $form;
            }

            return new class extends SettingsPage
            {
                protected $form = [
                    'tabs' => [
                        'general' => [
                            'fields' => [
                                [ 'name' => 'forms_authorization_allowed', 'type' => 'text', 'validation' => 'nullable|string' ],
                                [ 'name' => 'forms_authorization_omitted', 'type' => 'text' ],
                            ],
                        ],
                    ],
                ];
            };
        }, 20, 2 );

        $payload = [
            'general' => [
                'forms_authorization_allowed' => 'declared',
                'forms_authorization_unknown_nested' => 'changed',
            ],
            'forms_authorization_allowed' => 'top-level override',
            'forms_authorization_unknown' => 'changed',
        ];

        $this->authenticateRole( Role::USER );
        $this->getJson( '/api/forms/ns.test-options-form' )->assertForbidden();
        $this->postJson( '/api/forms/ns.test-options-form', $payload )->assertForbidden();

        $this->authenticateRole( Role::ADMIN );
        ns()->option->set( 'forms_authorization_omitted', 'preserved' );
        $this->getJson( '/api/forms/ns.test-options-form' )->assertOk();
        $this->postJson( '/api/forms/ns.test-options-form', $payload )->assertOk();

        $table = ( new Option )->getTable();
        $this->assertDatabaseHas( $table, [ 'key' => 'forms_authorization_allowed', 'value' => 'declared' ] );
        $this->assertDatabaseMissing( $table, [ 'key' => 'forms_authorization_unknown' ] );
        $this->assertDatabaseMissing( $table, [ 'key' => 'forms_authorization_unknown_nested' ] );
        $this->assertDatabaseHas( $table, [ 'key' => 'forms_authorization_omitted', 'value' => 'preserved' ] );
    }

    public function test_user_profile_form_remains_accessible_to_its_owner(): void
    {
        $user = $this->authenticateRole( Role::USER );

        $this->getJson( '/api/forms/ns.user-profile' )->assertOk();
        $this->postJson( '/api/forms/ns.user-profile', [
            'security' => [],
            'attribute' => [],
            'personal' => [
                'first_name' => 'Test Profile',
                'last_name' => '',
                'gender' => '',
                'phone' => '',
                'pobox' => '',
            ],
            'forms_authorization_probe' => 'changed',
        ] )->assertOk();

        $this->assertSame( 'Test Profile', $user->fresh()->first_name );
        $this->assertDatabaseMissing( ( new Option )->getTable(), [ 'key' => 'forms_authorization_probe' ] );
    }

    private function authenticateRole( string $role ): User
    {
        $user = User::factory()->make( [
            'username' => 'forms-test-' . Str::random( 12 ),
            'active' => true,
        ] );

        unset( $user->email_verified_at );
        $user->save();
        $user->assignRole( $role );

        $attribute = new UserAttribute;
        $attribute->user_id = $user->id;
        $attribute->save();

        Sanctum::actingAs( $user, [ '*' ] );

        return $user;
    }
}
