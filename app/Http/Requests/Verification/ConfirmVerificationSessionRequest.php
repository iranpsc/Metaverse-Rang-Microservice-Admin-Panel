<?php

namespace App\Http\Requests\Verification;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmVerificationSessionRequest extends FormRequest
{
    public function rules(): array
    {
        $authenticator = $this->input('method') === 'authenticator';
        $rules = ['method' => ['sometimes', 'required', 'in:sms,authenticator']];

        if ($authenticator) {
            $rules['authenticator_code'] = ['required', 'string', 'regex:/\A[0-9]{6}\z/'];
        }

        if ($authenticator || app()->environment('production')) {
            $min = (int) config('phone_verification.min_duration_minutes', 5);
            $max = (int) config('phone_verification.max_duration_minutes', 50);

            $rules['duration_minutes'] = ['required', 'integer', "min:{$min}", "max:{$max}"];
        }

        if (! $authenticator && app()->environment('production')) {
            $rules['phone_verification'] = ['required', 'integer', 'digits:6', 'is_valid_verify_code'];
        }

        return $rules;
    }
}
