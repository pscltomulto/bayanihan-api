<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\IdType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreVerificationRequest;
use App\Http\Resources\V1\VerificationResource;
use App\Models\User;
use App\Services\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Me
 */
class VerificationController extends Controller
{
    /**
     * Submit my ID
     *
     * Uploads a government ID photo and a selfie (jpg, png or webp, at most 8 MB
     * each) for an admin to review. Needs tier 1, or tier 2 when `reverify_required`
     * is true on `GET /me` (back after 90 days idle). The images are stored privately
     * and never returned. The ID and selfie consent (`id_consent_version`, the
     * current version only) is recorded with the check; a refused check keeps
     * no consent. Suspended users get 403.
     *
     * @authenticated
     *
     * @bodyParam id_type string required One of philsys, drivers_license, passport, umid, postal, voters, other. Example: philsys
     * @bodyParam id_image file required A photo of the ID. No-example
     * @bodyParam selfie file required A selfie. No-example
     * @bodyParam id_consent_version string required The ID and selfie consent version the user ticked; it is stored with the check. Example: 2026-12-01
     *
     * @response 201 {"data": {"status": "pending", "submitted_at": "2026-10-23T05:12:00Z", "reject_reason": null, "reviewed_at": null}}
     * @response 403 {"message": "Your account tier does not allow this yet.", "code": "TIER_TOO_LOW", "errors": {}}
     * @response 409 {"message": "Your ID is already waiting for review.", "code": "VERIFICATION_PENDING", "errors": {}}
     * @response 409 {"message": "Your ID is already verified.", "code": "ALREADY_VERIFIED", "errors": {}}
     * @response 422 {"message": "The id type field is required.", "code": "VALIDATION_FAILED", "errors": {"id_type": ["The id type field is required."]}}
     * @response 422 scenario="No ID consent" {"message": "The ID consent is required.", "code": "VALIDATION_FAILED", "errors": {"id_consent_version": ["The ID consent is required."]}}
     * @response 403 scenario="Terms not accepted" {"message": "Accept the Terms of Service and Privacy notice to continue.", "code": "CONSENT_REQUIRED", "errors": {}}
     */
    public function store(StoreVerificationRequest $request, VerificationService $verifications): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $verification = $verifications->submit(
            $user,
            IdType::from($request->validated('id_type')),
            $request->file('id_image'),
            $request->file('selfie'),
            $request->validated('id_consent_version'),
            $request->ip(),
            $request->userAgent(),
        );

        return (new VerificationResource($verification))->response()->setStatusCode(201);
    }

    /**
     * Show my ID check
     *
     * The latest ID check and its review outcome, or data null if none was submitted.
     *
     * @authenticated
     *
     * @response 200 {"data": {"status": "rejected", "submitted_at": "2026-10-22T05:12:00Z", "reject_reason": "blurry", "reviewed_at": "2026-10-23T01:30:00Z"}}
     * @response 200 scenario="Never submitted" {"data": null}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function show(Request $request): JsonResponse|VerificationResource
    {
        /** @var User $user */
        $user = $request->user();
        $verification = $user->latestVerification;

        return $verification === null ? response()->json(['data' => null]) : new VerificationResource($verification);
    }
}
