<?php

namespace App\Providers;

use App\Http\Middleware\EnsureActiveUserSession;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\CoreService;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        // ...
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot( CoreService $coreService )
    {
        $coreService->registerGatePermissions();

        Sanctum::usePersonalAccessTokenModel( PersonalAccessToken::class );

        Sanctum::authenticateAccessTokensUsing( function ( $token, bool $isValid ): bool {
            $user = $token->tokenable;

            return $isValid && ( ! $user instanceof User || $user->active );
        } );

        Event::listen( Login::class, function ( Login $event ): void {
            if ( $event->guard === 'web' && $event->user instanceof User && request()->hasSession() ) {
                request()->session()->put( EnsureActiveUserSession::VERSION_KEY, $event->user->auth_session_version );
            }
        } );
    }
}
