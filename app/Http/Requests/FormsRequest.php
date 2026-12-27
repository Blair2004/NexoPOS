<?php

namespace App\Http\Requests;

use App\Services\SettingsPage;
use Illuminate\Foundation\Http\FormRequest;
use TorMorten\Eventy\Facades\Events;

class FormsRequest extends FormRequest
{
    private ?SettingsPage $formInstance = null;

    public function authorize(): bool
    {
        return $this->getFormInstance()->canSaveForm();
    }

    public function rules(): array
    {
        return $this->getFormInstance()->validateForm( $this );
    }

    /**
     * Resolve the same form, including its identifier, for authorization,
     * validation and saving.
     */
    public function getFormInstance(): SettingsPage
    {
        if ( $this->formInstance === null ) {
            $instance = Events::filter( 'ns.forms', [], $this->route( 'resource' ), $this->route( 'identifier' ) );

            abort_unless( $instance instanceof SettingsPage, 404 );

            $this->formInstance = $instance;
        }

        return $this->formInstance;
    }
}
