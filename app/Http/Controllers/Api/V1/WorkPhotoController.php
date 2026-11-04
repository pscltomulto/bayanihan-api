<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TaskPhotoKind;
use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Services\TaskService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * @group Work
 */
class WorkPhotoController extends Controller
{
    /**
     * Show a work photo
     *
     * A before or after photo of the worker's report, served only through the
     * 30-minute signed URL that the task gives to the poster and the worker.
     * No token is needed.
     *
     * @unauthenticated
     *
     * @response 200 scenario="The JPEG" <binary>
     * @response 403 {"message": "Invalid signature.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(Task $task, string $kind, int $sort): Response
    {
        $photo = TaskPhoto::query()
            ->where('task_id', $task->id)
            ->where('kind', $kind === 'before' ? TaskPhotoKind::Before : TaskPhotoKind::Proof)
            ->where('sort', $sort)
            ->firstOrFail();

        $jpeg = Storage::disk(TaskService::WORK_DISK)->get($photo->path);
        abort_if($jpeg === null, 404);

        return new Response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=1800',
        ]);
    }
}
