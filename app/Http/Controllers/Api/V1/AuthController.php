<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Domain\NotAWebAppOrigin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RequestOtpRequest;
use App\Http\Requests\Api\V1\VerifyOtpRequest;
use App\Http\Resources\V1\MeResource;
use App\Models\User;
use App\Services\AuthService;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Auth
 *
 * Phone sign-in with a six-digit SMS code, and signing out.
 */
class AuthController extends Controller
{
    /**
     * Get a CSRF token
     *
     * For the web app on an allowed origin only: starts its session cookie and
     * returns the token to send as X-CSRF-TOKEN on every POST, PATCH, PUT and
     * DELETE. Keep it in memory; sign-in returns a new one. Limit: 120 a
     * minute per address.
     *
     * @unauthenticated
     *
     * @response 200 {"data": {"csrf_token": "Jx4Q0nV9mT2bR7wL5cY8eK1sH6uA3dF0gP9zN4oI"}}
     * @response 403 scenario="Not from an allowed web app origin" {"message": "This request does not come from the web app.", "code": "NOT_A_WEB_APP_ORIGIN", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function csrf(Request $request): JsonResponse
    {
        if (! $request->hasSession()) {
            throw new NotAWebAppOrigin;
        }

        return response()->json(['data' => ['csrf_token' => $request->session()->token()]]);
    }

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
     * @bodyParam phone string required A Philippine mobile number: 09XXXXXXXXX, 9XXXXXXXXX, 639XXXXXXXXX or +639XXXXXXXXX. Example: 09XXXXXXXXX
     *
     * @response 202 {"data": {"expires_in": 300, "resend_in": 60}}
     * @response 422 {"message": "Enter a Philippine mobile number, e.g. 09XXXXXXXXX.", "code": "VALIDATION_FAILED", "errors": {"phone": ["Enter a Philippine mobile number, e.g. 09XXXXXXXXX."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function requestOtp(RequestOtpRequest $request, OtpService $otp): JsonResponse
    {
        $otp->request($request->phone(), $request->deviceId(), (string) $request->ip());

        return response()->json([
            'data' => ['expires_in' => OtpService::TTL_SECONDS, 'resend_in' => OtpService::RESEND_SECONDS],
        ], 202);
    }

    /**
     * Sign in with the code
     *
     * Checks the latest code for the phone and returns an app token with the
     * signed-in user's profile. A new phone creates the account at tier 0.
     * A wrong code counts as an attempt; the code locks after 5. Limits: 10
     * attempts per phone and 30 per IP each hour. The token expires 90 days
     * after it was last used.
     *
     * From the web app (an allowed origin, with its session cookie and
     * X-CSRF-TOKEN) no token is issued: the session is signed in and the answer
     * carries a new csrf_token instead.
     *
     * Show "Before you start" whenever `user.consent.required` is true (not only
     * when `is_new` is): until `POST /me/consents` records the current Terms
     * and Privacy versions every write answers 403 `CONSENT_REQUIRED`.
     *
     * @unauthenticated
     *
     * @bodyParam phone string required The same phone the code was sent to, in any supported format. Example: 09XXXXXXXXX
     * @bodyParam code string required The 6-digit code. Example: 482913
     * @bodyParam device_name string Names the token, e.g. the phone model: letters, numbers, spaces and . _ ( ) -, at most 40 characters. Example: Redmi Note 12
     *
     * @response 200 {"data": {"token": "bayn_Xc9T2s0mK4PZ7xq1vBdQh3RwYfN8LuEj5aGt6oWb2c1e0a9f", "is_new": true, "user": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639XXXXXXXXX", "display_name": null, "photo_url": null, "bio": null, "language": "fil", "barangay": null, "tier": 0, "status": "active", "suspended_reason": null, "profile_complete": false, "missing": ["display_name", "photo", "barangay", "bio"], "skills": [], "reverify_required": false, "can_post": false, "post_blocked_reason": "tier_too_low", "verification": null, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0, "standing": 100}, "consent": {"required": true, "terms_version": "2026-12-01", "privacy_version": "2026-12-01", "accepted_at": null}, "created_at": "2026-10-23T05:12:00Z"}}}
     * @response 200 scenario="Web app (session cookie)" {"data": {"is_new": false, "csrf_token": "Jx4Q0nV9mT2bR7wL5cY8eK1sH6uA3dF0gP9zN4oI", "user": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639XXXXXXXXX", "display_name": null, "photo_url": null, "bio": null, "language": "fil", "barangay": null, "tier": 0, "status": "active", "suspended_reason": null, "profile_complete": false, "missing": ["display_name", "photo", "barangay", "bio"], "skills": [], "reverify_required": false, "can_post": false, "post_blocked_reason": "tier_too_low", "verification": null, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0, "standing": 100}, "consent": {"required": true, "terms_version": "2026-12-01", "privacy_version": "2026-12-01", "accepted_at": null}, "created_at": "2026-10-23T05:12:00Z"}}}
     * @response 419 scenario="Web app without a valid X-CSRF-TOKEN" {"message": "Page expired.", "code": "PAGE_EXPIRED", "errors": {}}
     * @response 403 {"message": "This account is closed.", "code": "ACCOUNT_CLOSED", "errors": {}}
     * @response 422 {"message": "That code is not right.", "code": "OTP_INVALID", "errors": {"attempts_left": 3}}
     * @response 422 {"message": "That code has expired. Request a new one.", "code": "OTP_EXPIRED", "errors": {}}
     * @response 429 {"message": "Too many wrong codes. Request a new one.", "code": "OTP_LOCKED", "errors": {"retry_after": 240}}
     */
    public function verifyOtp(VerifyOtpRequest $request, AuthService $auth): JsonResponse
    {
        $session = $request->attributes->get('sanctum') === true && $request->hasSession() ? $request->session() : null;
        $result = $auth->signIn($request->phone(), $request->validated('code'), (string) $request->ip(), $request->validated('device_name'), $session);
        $user = (new MeResource($result['user']))->resolve($request);

        return response()->json([
            'data' => $session === null
                ? ['token' => $result['token'], 'is_new' => $result['is_new'], 'user' => $user]
                : ['is_new' => $result['is_new'], 'csrf_token' => $session->token(), 'user' => $user],
        ]);
    }

    /**
     * Sign out
     *
     * Deletes the token this request was made with and the push device registered
     * with it, or ends the web app's session. Other devices stay signed in.
     *
     * @authenticated
     *
     * @response 204 scenario="Signed out"
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function destroyToken(Request $request, AuthService $auth): Response
    {
        /** @var User $user */
        $user = $request->user();
        $auth->signOut($user, $request->hasSession() ? $request->session() : null);

        return response()->noContent();
    }

    /**
     * Sign out everywhere
     *
     * Deletes every token and every push device of the account and ends every
     * web app session, including this one. Use it when a "New sign-in" notice
     * wasn't you.
     *
     * @authenticated
     *
     * @response 204 scenario="Signed out on every device"
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function revokeAllTokens(Request $request, AuthService $auth): Response
    {
        /** @var User $user */
        $user = $request->user();
        $auth->revokeAll($user, $request->hasSession() ? $request->session() : null);

        return response()->noContent();
    }
}
