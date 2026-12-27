<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    protected function authenticate( $request, array $guards )
    {
        parent::authenticate( $request, $guards );

        $user = $request->user();

        if ( $user instanceof User && ! $user->active ) {
            $this->unauthenticated( $request, $guards );
        }
    }

    /**
     * Get the path the user should be redirected to when they are not authenticated.
     *
     * @param  Request     $request
     * @return string|null
     */
    protected function redirectTo( $request )
    {
        if ( ! $request->expectsJson() ) {
            $data = [
                'redirect' => $request->fullUrl(),
            ];

            if ( $request->hasSession() ) {
                $request->session()->put( 'redirect', $request->fullUrl() );
            }

            return ns()->route( 'ns.login', $data );
        }
    }
}
