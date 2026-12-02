<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreConsentRequest;
use App\Http\Resources\V1\MeResource;
use App\Models\User;
use App\Services\ConsentService;

/**
 * @group Me
 */
class MeConsentController extends Controller
{
    /**
     * Accept the Terms and Privacy notice
     *
     * Records that the user accepted the Terms of Service and Privacy notice
     * versions shown by the app, with the time, address and user agent. Send
     * the versions from `consent` on `GET /me`; any other version answers 422
     * (reload the text). Repeating it changes nothing. Until it is done every
     * write answers 403 `CONSENT_REQUIRED`. Declining records nothing: sign
     * out instead. Suspended users can accept.
     *
     * @authenticated
     *
     * @bodyParam terms_version string required The Terms of Service version shown. Example: 2026-12-01
     * @bodyParam privacy_version string required The Privacy notice version shown. Example: 2026-12-01
     *
     * @response 200 {"data": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639XXXXXXXXX", "display_name": null, "photo_url": null, "bio": null, "language": "fil", "barangay": null, "tier": 0, "status": "active", "suspended_reason": null, "profile_complete": false, "missing": ["display_name", "photo", "barangay", "bio"], "skills": [], "reverify_required": false, "can_post": false, "post_blocked_reason": "tier_too_low", "verification": null, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0, "standing": 100}, "consent": {"required": false, "terms_version": "2026-12-01", "privacy_version": "2026-12-01", "accepted_at": "2026-12-03T01:14:00Z"}, "created_at": "2026-12-03T01:12:00Z"}}
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 403 {"message": "This account is closed.", "code": "ACCOUNT_CLOSED", "errors": {}}
     * @response 422 {"message": "These terms have been updated. Reload and read them again.", "code": "VALIDATION_FAILED", "errors": {"terms_version": ["These terms have been updated. Reload and read them again."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreConsentRequest $request, ConsentService $consents): MeResource
    {
        /** @var User $user */
        $user = $request->user();

        $consents->acceptTerms(
            $user,
            $request->validated('terms_version'),
            $request->validated('privacy_version'),
            $request->ip(),
            $request->userAgent(),
        );

        return new MeResource($user);
    }
}
