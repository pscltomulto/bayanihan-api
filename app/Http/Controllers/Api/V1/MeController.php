<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdatePhotoRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Requests\Api\V1\UpdateSkillsRequest;
use App\Http\Resources\V1\MeResource;
use App\Http\Resources\V1\SkillResource;
use App\Models\Category;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Me
 *
 * The signed-in user's own profile.
 */
class MeController extends Controller
{
    /**
     * Show my profile
     *
     * The signed-in user's profile, including the phone, tier, the fields still
     * missing for tier 1, skills and the latest ID check status. Suspended users
     * can read it and see the reason. `consent` gives the current Terms and
     * Privacy versions and whether the user still has to accept them.
     *
     * @authenticated
     *
     * @responseField data.post_blocked_reason string Why posting a task would be refused, in the order the checks run: suspended, closed, consent_required, tier_too_low, dormant_review, reverify_required; null when can_post is true.
     * @responseField data.consent object Whether consent is required (true until the current terms_version and privacy_version are accepted with POST /me/consents) and accepted_at, when they were (null while required).
     *
     * @response 200 {"data": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639XXXXXXXXX", "display_name": "Maria Santos", "photo_url": "http://localhost:8000/storage/users/01JB3X5V8Y2K4M6N8P0Q2R4S6T/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "bio": "Laundry and house cleaning, Poblacion area.", "language": "fil", "barangay": {"key": "poblacion-1", "name": "Poblacion 1"}, "tier": 1, "status": "active", "suspended_reason": null, "profile_complete": true, "missing": [], "skills": [{"key": "laundry", "label": "Paglalaba"}], "reverify_required": false, "can_post": true, "post_blocked_reason": null, "verification": {"status": "pending"}, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0, "standing": 100}, "consent": {"required": false, "terms_version": "2026-12-01", "privacy_version": "2026-12-01", "accepted_at": "2026-10-23T05:13:00Z"}, "created_at": "2026-10-23T05:12:00Z"}}
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function show(Request $request): MeResource
    {
        /** @var User $user */
        $user = $request->user();

        return new MeResource($user);
    }

    /**
     * Update my profile
     *
     * Changes only the fields sent. When display_name, photo, barangay and bio
     * are all set, a tier 0 user becomes tier 1. A field that is already set
     * can't be blanked. Suspended users get 403.
     *
     * @authenticated
     *
     * @bodyParam display_name string 2 to 40 characters. Example: Maria Santos
     * @bodyParam bio string At most 300 characters. Example: Laundry and house cleaning, Poblacion area.
     * @bodyParam language string en or fil. Example: fil
     * @bodyParam barangay string The key of an active barangay. Example: poblacion-1
     *
     * @response 200 {"data": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639XXXXXXXXX", "display_name": "Maria Santos", "photo_url": "http://localhost:8000/storage/users/01JB3X5V8Y2K4M6N8P0Q2R4S6T/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "bio": "Laundry and house cleaning, Poblacion area.", "language": "fil", "barangay": {"key": "poblacion-1", "name": "Poblacion 1"}, "tier": 1, "status": "active", "suspended_reason": null, "profile_complete": true, "missing": [], "skills": [{"key": "laundry", "label": "Paglalaba"}], "reverify_required": false, "can_post": true, "post_blocked_reason": null, "verification": null, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0, "standing": 100}, "consent": {"required": false, "terms_version": "2026-12-01", "privacy_version": "2026-12-01", "accepted_at": "2026-10-23T05:13:00Z"}, "created_at": "2026-10-23T05:12:00Z"}}
     * @response 422 {"message": "The display name field must be at least 2 characters.", "code": "VALIDATION_FAILED", "errors": {"display_name": ["The display name field must be at least 2 characters."]}}
     * @response 403 {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function update(UpdateProfileRequest $request, ProfileService $profiles): MeResource
    {
        /** @var User $user */
        $user = $request->user();

        return new MeResource($profiles->update($user, $request->validated()));
    }

    /**
     * Upload my photo
     *
     * Replaces the profile photo (jpg, png or webp, at most 5 MB). The old photo
     * is deleted. Can complete tier 1. Suspended users get 403.
     *
     * @authenticated
     *
     * @bodyParam photo file required The photo. No-example
     *
     * @response 200 {"data": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639XXXXXXXXX", "display_name": "Maria Santos", "photo_url": "http://localhost:8000/storage/users/01JB3X5V8Y2K4M6N8P0Q2R4S6T/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "bio": "Laundry and house cleaning, Poblacion area.", "language": "fil", "barangay": {"key": "poblacion-1", "name": "Poblacion 1"}, "tier": 1, "status": "active", "suspended_reason": null, "profile_complete": true, "missing": [], "skills": [{"key": "laundry", "label": "Paglalaba"}], "reverify_required": false, "can_post": true, "post_blocked_reason": null, "verification": null, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0, "standing": 100}, "consent": {"required": false, "terms_version": "2026-12-01", "privacy_version": "2026-12-01", "accepted_at": "2026-10-23T05:13:00Z"}, "created_at": "2026-10-23T05:12:00Z"}}
     * @response 422 {"message": "The photo field must be a file of type: jpg, jpeg, png, webp.", "code": "VALIDATION_FAILED", "errors": {"photo": ["The photo field must be a file of type: jpg, jpeg, png, webp."]}}
     * @response 403 {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     */
    public function updatePhoto(UpdatePhotoRequest $request, ProfileService $profiles): MeResource
    {
        /** @var User $user */
        $user = $request->user();

        return new MeResource($profiles->updatePhoto($user, $request->file('photo')));
    }

    /**
     * Set my skills
     *
     * Replaces the skills with up to 5 active category keys; an empty list
     * clears them. Labels follow the user's language. Suspended users get 403.
     *
     * @authenticated
     *
     * @bodyParam categories string[] required Category keys, at most 5, no duplicates. Example: ["laundry", "errands_delivery"]
     *
     * @response 200 {"data": [{"key": "laundry", "label": "Paglalaba"}, {"key": "errands_delivery", "label": "Utos at padala"}]}
     * @response 422 {"message": "The selected categories.1 is invalid.", "code": "VALIDATION_FAILED", "errors": {"categories.1": ["The selected categories.1 is invalid."]}}
     * @response 403 {"message": "This account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function updateSkills(UpdateSkillsRequest $request, ProfileService $profiles): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $skills = $profiles->syncSkills($user, $request->validated('categories'));

        return response()->json([
            'data' => $skills->map(fn (Category $category) => (new SkillResource($category, $user->language))->resolve($request))->all(),
        ]);
    }
}
