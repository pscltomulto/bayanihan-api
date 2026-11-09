<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\StreamsWorkPhotos;
use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Task;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a task's start or proof photo to staff. Each photo opened is a
 * sensitive view (Q14).
 */
class TaskPhotoController extends Controller
{
    use StreamsWorkPhotos;

    public function __invoke(Request $request, string $task, string $photo, AdminGate $gate, AdminLogger $logger): StreamedResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $model = Task::withTrashed()->where('ulid', strtolower($task))->firstOrFail();

        abort_unless(preg_match(self::WORK_PHOTO, $photo) === 1, 404);
        $gate->assertNotSelf($staff, $model);

        $path = $this->workPhotoPath($model->id, $photo) ?? abort(404);

        $logger->view($staff, $model, "Opened a task photo ({$photo})");

        return $this->streamWorkPhoto($path);
    }
}
