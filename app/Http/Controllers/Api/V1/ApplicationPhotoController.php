<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationPhoto;
use App\Services\ApplicationService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @group Applications
 */
class ApplicationPhotoController extends Controller
{
    /**
     * Show an application photo
     *
     * Served only through the 30-minute signed URL that the application
     * responses give to the poster and the applicant. No token is needed.
     *
     * @unauthenticated
     *
     * @urlParam application_ulid string required The application's ulid. Example: 01JBG2K4M6P8R0T2V4X6Z8B0D2
     * @urlParam sort integer required The photo's position, from 1. Example: 1
     *
     * @response 200 scenario="The JPEG" <binary>
     * @response 403 {"message": "Invalid signature.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(Application $application, int $sort): StreamedResponse
    {
        $photo = ApplicationPhoto::query()->where('application_id', $application->id)->where('sort', $sort)->firstOrFail();

        return Storage::disk(ApplicationService::PHOTO_DISK)->response($photo->path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=1800',
        ]);
    }
}
