<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\MeResource;
use App\Models\User;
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
     * can read it and see the reason.
     *
     * @authenticated
     *
     * @response 200 {"data": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "phone": "+639171234567", "display_name": "Maria Santos", "photo_url": "http://localhost:8000/storage/users/01JB3X5V8Y2K4M6N8P0Q2R4S6T/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "bio": "Laundry and house cleaning, Poblacion area.", "language": "fil", "barangay": {"key": "poblacion", "name": "Poblacion"}, "tier": 1, "status": "active", "suspended_reason": null, "profile_complete": true, "missing": [], "skills": [{"key": "laundry", "label": "Paglalaba"}], "verification": {"status": "pending"}, "stats": {"rating_avg": "0.0", "rating_count": 0, "tasks_done": 0, "tasks_posted": 0}, "created_at": "2026-10-23T05:12:00Z"}}
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     */
    public function show(Request $request): MeResource
    {
        /** @var User $user */
        $user = $request->user();

        return new MeResource($user);
    }
}
