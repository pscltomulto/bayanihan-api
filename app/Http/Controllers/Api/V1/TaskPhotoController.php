<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTaskPhotoRequest;
use App\Http\Resources\V1\TaskPhotoResource;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;

/**
 * @group Tasks
 */
class TaskPhotoController extends Controller
{
    /**
     * Add a task photo
     *
     * One photo per request, at most 4 per task, while the task is open (held
     * included). Poster only. The photo is re-encoded as a JPEG of at most
     * 1,600 px with all EXIF data (GPS included) removed, and is public with the
     * task. 30 uploads per user per hour.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam photo file required jpg, png or webp, at most 5 MB. No-example
     *
     * @response 201 {"data": {"url": "http://localhost:8000/storage/tasks/01JBF6Q2M8R4T6V8X0Z2B4D6F8/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "sort": 0}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "You have reached the limit for this.", "code": "LIMIT_REACHED", "errors": {"limit": "max_task_photos", "max": 4}}
     * @response 409 {"message": "Photos can only be added while the task is open.", "code": "INVALID_TRANSITION", "errors": {"status": "cancelled"}}
     * @response 422 {"message": "The photo field must be a file of type: jpg, jpeg, png, webp.", "code": "VALIDATION_FAILED", "errors": {"photo": ["The photo field must be a file of type: jpg, jpeg, png, webp."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreTaskPhotoRequest $request, Task $task, TaskService $tasks): JsonResponse
    {
        /** @var UploadedFile $file */
        $file = $request->file('photo');
        $photo = $tasks->addPhoto($task, $file);

        return (new TaskPhotoResource($photo))->response()->setStatusCode(201);
    }
}
