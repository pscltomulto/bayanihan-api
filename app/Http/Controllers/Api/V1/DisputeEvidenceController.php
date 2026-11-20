<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Services\TaskService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * @group Disputes
 */
class DisputeEvidenceController extends Controller
{
    /**
     * Show a dispute photo
     *
     * One evidence photo, served only through the 30-minute signed URL that
     * the dispute gives to its two parties. No token is needed.
     *
     * @unauthenticated
     *
     * @urlParam dispute_ulid string required The dispute's ulid. Example: 01JCA3D5F7H9K1M3P5R7T9V1X3
     * @urlParam id string required The evidence photo's ulid. Example: 01JCA4E6G8J0M2P4R6T8W0Y2A4
     *
     * @response 200 scenario="The JPEG" <binary>
     * @response 403 {"message": "Invalid signature.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(Dispute $dispute, string $evidence): Response
    {
        $photo = DisputeEvidence::query()->where('dispute_id', $dispute->id)->where('ulid', strtolower($evidence))->firstOrFail();

        $jpeg = Storage::disk(TaskService::WORK_DISK)->get($photo->path);
        abort_if($jpeg === null, 404);

        return new Response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=1800',
        ]);
    }
}
