<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Verification\ConfirmAuthenticatorEnrollmentRequest;
use App\Services\AdminAuthenticatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class AuthenticatorEnrollmentController extends Controller
{
    public function __construct(private readonly AdminAuthenticatorService $authenticator) {}

    public function store(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ['provisioning_uri' => $this->authenticator->beginEnrollment(Auth::guard('admin')->user())],
        ])->header('Cache-Control', 'no-store');
    }

    public function confirm(ConfirmAuthenticatorEnrollmentRequest $request): JsonResponse
    {
        $this->authenticator->completeEnrollment(
            Auth::guard('admin')->user(),
            $request->validated('authenticator_code'),
        );

        return response()->json([
            'success' => true,
            'message' => 'برنامه رمزساز با موفقیت فعال شد.',
        ]);
    }
}
