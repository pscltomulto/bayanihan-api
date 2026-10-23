<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RequestOtpRequest;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;

/**
 * @group Auth
 *
 * Phone sign-in with a six-digit SMS code, and signing out.
 */
class AuthController extends Controller
{
    /**
     * Request a sign-in code
     *
     * Sends a six-digit code to the phone. Always answers 202 with the same body,
     * whether or not the phone has an account. Limits: 3 codes per phone, 5 per
     * device and 20 per IP each hour, and 60 seconds between codes for one phone.
     *
     * @unauthenticated
     *
     * @header X-Device-Id A stable id for the install, 8 to 100 characters. Example: 3f9c2a7e-device-01
     *
     * @bodyParam phone string required A Philippine mobile number: 09171234567, 9171234567, 639171234567 or +639171234567. Example: 09171234567
     *
     * @response 202 {"data": {"expires_in": 300, "resend_in": 60}}
     * @response 422 {"message": "Enter a Philippine mobile number, e.g. 09171234567.", "code": "VALIDATION_FAILED", "errors": {"phone": ["Enter a Philippine mobile number, e.g. 09171234567."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {}}
     */
    public function requestOtp(RequestOtpRequest $request, OtpService $otp): JsonResponse
    {
        $otp->request($request->phone(), $request->deviceId(), (string) $request->ip());

        return response()->json([
            'data' => ['expires_in' => OtpService::TTL_SECONDS, 'resend_in' => OtpService::RESEND_SECONDS],
        ], 202);
    }
}
