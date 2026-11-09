<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TaskPhotoKind;
use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a task's start or proof photo (before-{sort}, proof-{sort}) to
 * staff, never cached and never through a signed URL. Each photo opened is
 * a sensitive view (Q14).
 */
class TaskPhotoController extends Controller
{
    public function __invoke(Request $request, string $task, string $photo, AdminGate $gate, AdminLogger $logger): StreamedResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $model = Task::withTrashed()->where('ulid', strtolower($task))->firstOrFail();

        abort_unless(preg_match('/^(before|proof)-(\d+)$/', $photo, $match) === 1, 404);
        $gate->assertNotSelf($staff, $model);

        $path = TaskPhoto::query()
            ->where('task_id', $model->id)
            ->where('kind', TaskPhotoKind::from($match[1]))
            ->where('sort', (int) $match[2])
            ->value('path');

        abort_if(! is_string($path), 404);

        $logger->view($staff, $model, "Opened a task photo ({$photo})");

        return Storage::disk(TaskService::WORK_DISK)->response($path, 'photo.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
