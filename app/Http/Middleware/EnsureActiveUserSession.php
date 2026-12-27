<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUserSession
{
    public const VERSION_KEY = 'nexopos.auth_session_version';

    public function handle( Request $request, Closure $next ): Response
    {
        if ( $request->hasSession() ) {
            $guard = Auth::guard( 'web' );
            $user = $guard->user();

            if ( $user instanceof User && ( ! $user->active || $request->session()->get( self::VERSION_KEY ) !== $user->auth_session_version ) ) {
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return $next( $request );
    }
}
