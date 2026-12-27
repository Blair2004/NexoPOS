<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureActiveUserSession;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DisabledUserAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_existing_bearer_tokens_are_revoked_when_a_user_is_disabled(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $token = $user->createToken( 'browser' )->plainTextToken;
        $secondToken = $user->createToken( 'mobile' )->plainTextToken;
        $otherToken = $other->createToken( 'other' )->plainTextToken;
        $rememberToken = $user->getRememberToken();

        $this->requestWithToken( $token )->assertOk()->assertJsonPath( 'id', $user->id )->assertJsonMissingPath( 'auth_session_version' );
        $user->update( [ 'active' => false ] );

        $this->requestWithToken( $token )->assertUnauthorized();
        $this->requestWithToken( $secondToken )->assertUnauthorized();
        $this->assertSame( 0, $user->tokens()->count() );
        $this->assertNotSame( $rememberToken, $user->fresh()->getRememberToken() );
        $this->requestWithToken( $otherToken )->assertOk()->assertJsonPath( 'id', $other->id );

        $user->update( [ 'active' => true ] );
        $this->requestWithToken( $token )->assertUnauthorized();
        $this->requestWithToken( $user->createToken( 'new' )->plainTextToken )->assertOk();
    }

    public function test_legacy_token_cannot_authenticate_an_already_disabled_user(): void
    {
        $user = $this->createUser();
        $token = $user->createToken( 'legacy' )->plainTextToken;

        // Simulate the state an existing installation may have before this fix.
        User::whereKey( $user->id )->update( [ 'active' => false ] );

        $this->requestWithToken( $token )->assertUnauthorized();
        $user->refresh()->update( [ 'active' => true ] );
        $this->requestWithToken( $token )->assertUnauthorized();
    }

    public function test_disabled_user_cannot_reuse_existing_web_session(): void
    {
        $user = $this->createUser();
        $session = $this->signIn( $user );

        $this->requestWithSession( $session )->assertOk()->assertJsonPath( 'id', $user->id );

        $user->update( [ 'active' => false ] );

        $this->requestWithSession( $session )->assertUnauthorized();
        $this->resetGuards();
        $this->withSession( $session )->get( '/dashboard' )
            ->assertRedirect( route( 'ns.login', [ 'redirect' => url( '/dashboard' ) ] ) );
    }

    public function test_session_cannot_revive_after_disable_and_reenable_before_next_request(): void
    {
        $user = $this->createUser();
        $session = $this->signIn( $user );

        $user->update( [ 'active' => false ] );
        $user->update( [ 'active' => true ] );

        $this->requestWithSession( $session )->assertUnauthorized();
        $newSession = $this->signIn( $user->fresh() );
        $this->requestWithSession( $newSession )->assertOk()->assertJsonPath( 'id', $user->id );
    }

    public function test_admin_disabling_user_through_crud_revokes_existing_credentials(): void
    {
        $user = $this->createUser();
        $session = $this->signIn( $user );
        $token = $user->createToken( 'existing' )->plainTextToken;
        $administrator = Role::namespace( Role::ADMIN )->users()->firstOrFail();
        $administratorToken = $administrator->createToken( 'administrator' )->plainTextToken;

        $this->resetGuards();
        $this->withoutHeader( 'Origin' )->withToken( $administratorToken )
            ->putJson( '/api/crud/ns.users/' . $user->id, [
                'username' => $user->username,
                'general' => [
                    'email' => $user->email,
                    'active' => 0,
                    'roles' => $user->roles->pluck( 'id' )->all(),
                ],
            ] )->assertOk()->assertJsonPath( 'status', 'success' );

        $this->assertFalse( $user->fresh()->active );
        $this->requestWithToken( $token )->assertUnauthorized();
        $this->requestWithSession( $session )->assertUnauthorized();
        $this->requestWithToken( $administratorToken )->assertOk();
    }

    public function test_disabled_user_cannot_sign_in_again(): void
    {
        $user = $this->createUser();
        $user->update( [ 'active' => false ] );

        $this->resetGuards();
        $this->app[ 'session' ]->regenerateToken();
        $this->withHeader( 'X-CSRF-TOKEN', csrf_token() )->postJson( '/auth/sign-in', [
            'username' => $user->username,
            'password' => 'regression-password',
        ] )->assertForbidden();

        $this->assertGuest( 'web' );
    }

    public function test_ordinary_user_edit_preserves_existing_session_and_token(): void
    {
        $user = $this->createUser();
        $token = $user->createToken( 'existing' )->plainTextToken;
        $session = $this->signIn( $user );
        // Sessions issued before this migration have no version key.
        unset( $session[ EnsureActiveUserSession::VERSION_KEY ] );

        $user->update( [ 'username' => fake()->unique()->userName(), 'active' => true ] );

        $this->requestWithSession( $session )->assertOk();
        $this->requestWithToken( $token )->assertOk();
    }

    private function createUser(): User
    {
        $user = User::factory()->make( [
            'username' => fake()->unique()->userName(),
            'active' => true,
            'password' => Hash::make( 'regression-password' ),
        ] );
        unset( $user->email_verified_at );
        User::withoutEvents( fn () => $user->save() );
        $user->assignRole( Role::STORECASHIER );

        return $user;
    }

    private function resetGuards(): void
    {
        Auth::forgetGuards();
        Auth::shouldUse( 'web' );
        $this->flushSession();
    }

    private function requestWithToken( string $token )
    {
        $this->resetGuards();

        return $this->withoutHeader( 'Origin' )->withToken( $token )->getJson( '/api/user' );
    }

    private function signIn( User $user ): array
    {
        $this->resetGuards();
        $this->withoutHeader( 'Authorization' )->withoutHeader( 'Origin' );
        $this->app[ 'session' ]->regenerateToken();
        $this->withSession( [] )->withHeader( 'X-CSRF-TOKEN', csrf_token() )->postJson( '/auth/sign-in', [
            'username' => $user->username,
            'password' => 'regression-password',
        ] )->assertOk();

        return $this->app[ 'session' ]->all();
    }

    private function requestWithSession( array $session )
    {
        $this->resetGuards();
        $this->withoutHeader( 'Authorization' );

        return $this->withSession( $session )
            ->withHeader( 'Origin', 'http://nexopos-v4.std' )
            ->getJson( '/api/user' );
    }
}
