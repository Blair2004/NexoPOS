<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserRoleAssignmentAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_update_users_cannot_escalate_or_take_over_administrator_but_can_update_own_profile(): void
    {
        $role = $this->makeRole( [ 'update.users' ] );
        $actor = $this->makeUser( $role );
        $adminRole = Role::namespace( Role::ADMIN );
        $admin = $this->makeUser( $adminRole );
        Sanctum::actingAs( $actor, [ '*' ] );
        $this->assertTrue( Gate::allows( 'update.users' ) );
        $this->assertFalse( Gate::allows( 'update.roles' ) );
        $this->update( $actor, [ 'roles' => [ $adminRole->id ], 'first_name' => 'Rejected' ] )->assertForbidden();
        $this->assertFalse( $actor->fresh()->hasRoles( [ Role::ADMIN ] ) );
        $this->assertNotEquals( 'Rejected', $actor->fresh()->first_name );
        $this->update( $actor, [ 'roles' => [ (string) $role->id ], 'first_name' => 'Allowed' ] )->assertOk();
        $this->assertEquals( 'Allowed', $actor->fresh()->first_name );
        $this->update( $actor, [ 'first_name' => 'No roles submitted' ] )->assertOk();
        $this->assertEquals( 'No roles submitted', $actor->fresh()->first_name );
        $hash = $admin->password;
        $this->update( $admin, [ 'password' => 'changed-password', 'password_confirm' => 'changed-password' ] )->assertForbidden();
        $this->assertSame( $hash, $admin->fresh()->password );
    }

    public function test_creation_with_unauthorized_roles_is_rejected_before_saving(): void
    {
        $creator = $this->makeUser( $this->makeRole( [ 'create.users' ] ) );
        Sanctum::actingAs( $creator, [ '*' ] );
        $username = Str::random( 12 );
        $this->postJson( '/api/crud/ns.users', [ 'username' => $username, 'general' => [
            'email' => $username . '@example.invalid', 'password' => 'pass-test-123', 'password_confirm' => 'pass-test-123',
            'active' => 1, 'roles' => [ Role::namespace( Role::ADMIN )->id ],
        ] ] )->assertForbidden();
        $this->assertFalse( User::where( 'username', $username )->exists() );
        $this->postJson( '/api/crud/ns.users', [ 'username' => $username, 'general' => [
            'email' => $username . '@example.invalid', 'password' => 'pass-test-123', 'password_confirm' => 'pass-test-123',
            'active' => 1,
        ] ] )->assertOk();
        $this->assertTrue( User::where( 'username', $username )->exists() );

    }

    public function test_delegated_role_manager_cannot_grant_unheld_permissions_but_can_assign_lower_privileges(): void
    {
        $managerRole = $this->makeRole( [ 'update.users', 'update.roles', 'create.roles', 'read.users' ] );
        $manager = $this->makeUser( $managerRole );
        $lowerRole = $this->makeRole( [ 'read.users' ] );
        $target = $this->makeUser( $lowerRole );
        $adminRole = Role::namespace( Role::ADMIN );
        Sanctum::actingAs( $manager, [ '*' ] );
        $this->update( $target, [ 'roles' => [ $adminRole->id ] ] )->assertForbidden();
        $this->putJson( '/api/users/roles', [ $managerRole->namespace => [ 'manage.options' => true ] ] )->assertForbidden();
        $this->assertFalse( $managerRole->permissions()->get()->contains( 'namespace', 'manage.options' ) );
        $this->getJson( '/api/users/roles/' . $adminRole->id . '/clone' )->assertForbidden();
        $this->update( $target, [ 'roles' => [ $managerRole->id ] ] )->assertOk();
        $this->assertTrue( $target->fresh()->hasRoles( [ $managerRole->namespace ] ) );
        $this->putJson( '/api/users/roles', [ $lowerRole->namespace => [ 'update.users' => true ] ] )->assertOk();
        $this->assertTrue( $lowerRole->permissions()->get()->contains( 'namespace', 'update.users' ) );
    }

    public function test_admin_can_assign_administrator_role_and_modify_account(): void
    {
        $adminRole = Role::namespace( Role::ADMIN );
        $admin = $this->makeUser( $adminRole );
        $target = $this->makeUser( $this->makeRole( [] ) );
        Sanctum::actingAs( $admin, [ '*' ] );
        $this->update( $target, [ 'roles' => [ $adminRole->id ], 'password' => 'new-pass-123', 'password_confirm' => 'new-pass-123' ] )->assertOk();
        $this->assertTrue( $target->fresh()->hasRoles( [ Role::ADMIN ] ) );
        $this->assertTrue( Hash::check( 'new-pass-123', $target->fresh()->password ) );
    }

    private function makeRole( array $permissions ): Role
    {
        $role = Role::create( [ 'namespace' => 'test.' . Str::random( 12 ), 'name' => 'Test role ' . Str::random( 8 ) ] );
        $role->addPermissions( $permissions );

        return $role;
    }

    private function makeUser( Role $role ): User
    {
        $user = User::factory()->make( [ 'username' => Str::random( 16 ), 'active' => true ] );
        unset( $user->email_verified_at );
        $user->save();
        $user->assignRole( $role->namespace );

        return $user;
    }

    private function update( User $user, array $fields )
    {
        return $this->putJson( '/api/crud/ns.users/' . $user->id, [ 'username' => $user->username,
            'general' => array_merge( [ 'email' => $user->email ], $fields ),
        ] );
    }
}
