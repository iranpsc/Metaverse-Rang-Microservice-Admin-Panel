<?php

namespace App\Http\Requests\Verification;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmAuthenticatorEnrollmentRequest extends FormRequest
{
    public function rules(): array
    {
        return ['authenticator_code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']];
    }
}
