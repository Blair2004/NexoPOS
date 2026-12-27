<?php

/**
 * NexoPOS Controller
 *
 * @since  1.0
 **/

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\DashboardController;
use App\Http\Requests\FormsRequest;
use App\Services\SettingsPage;
use TorMorten\Eventy\Facades\Events as Hook;

class FormsController extends DashboardController
{
    public function getForm( $resource, $identifier = null )
    {
        /**
         * @var SettingsPage
         */
        $instance = Hook::filter( 'ns.forms', [], $resource, $identifier );

        abort_unless( $instance instanceof SettingsPage, 404 );
        abort_unless( $instance->canReadForm(), 403 );

        return $instance->getForm();
    }

    public function saveForm( FormsRequest $request, $resource, $identifier = null )
    {
        return $request->getFormInstance()->saveForm( $request );
    }
}
