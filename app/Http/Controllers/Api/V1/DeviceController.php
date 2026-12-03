<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DevicePlatform;
use App\Exceptions\Domain\WebPushNotAvailable;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDeviceRequest;
use App\Http\Resources\V1\DeviceResource;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\DeviceService;
use Illuminate\Http\JsonResponse;

/**
 * @group Me
 */
class DeviceController extends Controller
{
    /**
     * Register a push device
     *
     * Registers or refreshes the FCM token for push notices. At most 5 devices
     * per user; a sixth replaces the one seen least recently. A token registered
     * to another account moves to this one. Signing out removes the device registered
     * with that token. Suspended users may register. The web app (session cookie)
     * can't register: web push is not available yet.
     *
     * @authenticated
     *
     * @bodyParam fcm_token string required The FCM registration token, at most 255 characters. Example: fK3x9Qv2RzM:APA91bHq7Lw0Ys5Dt8Nc4Ue1Ia6Ob3Pd9Gf2Hj5Kl8Mn0Bv7Cx4Zs1
     * @bodyParam platform string required Only android for now. Example: android
     * @bodyParam app_version string The app version, at most 16 characters. Example: 1.0.3
     *
     * @response 201 {"data": {"platform": "android", "app_version": "1.0.3", "last_seen_at": "2026-10-23T05:12:00Z"}}
     * @response 403 scenario="Terms not accepted" {"message": "Accept the Terms of Service and Privacy notice to continue.", "code": "CONSENT_REQUIRED", "errors": {}}
     * @response 403 scenario="From the web app" {"message": "Push notifications are not available in the web app yet.", "code": "WEB_PUSH_NOT_AVAILABLE", "errors": {}}
     * @response 422 {"message": "The platform field is required.", "code": "VALIDATION_FAILED", "errors": {"platform": ["The platform field is required."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreDeviceRequest $request, DeviceService $devices): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            throw new WebPushNotAvailable;
        }

        $device = $devices->register(
            $user,
            $request->validated('fcm_token'),
            DevicePlatform::from($request->validated('platform')),
            $request->validated('app_version'),
            (int) $token->getKey(),
        );

        return (new DeviceResource($device))->response()->setStatusCode(201);
    }
}
