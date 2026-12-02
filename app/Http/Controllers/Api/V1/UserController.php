<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PublicUserResource;
use App\Models\User;

/**
 * @group Users
 *
 * Other users' public profiles.
 */
class UserController extends Controller
{
    /**
     * Show a public profile
     *
     * The public profile of any user who is not closed, deleted or the platform
     * account. Never includes the phone, legal name, birth date or account status.
     * The ulid is case-insensitive.
     *
     * @authenticated
     *
     * @urlParam ulid string required The user's ulid. Example: 01JB3X5V8Y2K4M6N8P0Q2R4S6T
     *
     * @response 200 {"data": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Maria Santos", "photo_url": "http://localhost:8000/storage/users/01JB3X5V8Y2K4M6N8P0Q2R4S6T/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "bio": "Laundry and house cleaning, Poblacion area.", "barangay": {"key": "poblacion-1", "name": "Poblacion 1"}, "verified": true, "rating_avg": "4.8", "rating_count": 12, "tasks_done": 15, "tasks_posted": 3, "member_since": "2026-10-23T05:12:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function show(string $ulid): PublicUserResource
    {
        return new PublicUserResource(User::query()->visibleToPublic()->where('ulid', strtolower($ulid))->firstOrFail());
    }
}
