<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TaskPhotoKind;
use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\TaskPhoto;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a dispute's evidence photo (by its ulid) or the task's start and
 * proof photos (before-{sort}, proof-{sort}) to staff, never cached and
 * never through a signed URL. Each photo opened is a sensitive view (Q14).
 */
class DisputePhotoController extends Controller
{
    public function __invoke(Request $request, Dispute $dispute, string $photo, AdminGate $gate, AdminLogger $logger): StreamedResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $gate->assertNotSelf($staff, $dispute);

        if (preg_match('/^(before|proof)-(\d+)$/', $photo, $match) === 1) {
            $path = TaskPhoto::query()
                ->where('task_id', $dispute->task_id)
                ->where('kind', TaskPhotoKind::from($match[1]))
                ->where('sort', (int) $match[2])
                ->value('path');
        } else {
            $path = DisputeEvidence::query()->where('dispute_id', $dispute->id)->where('ulid', $photo)->value('path');
        }

        abort_if(! is_string($path), 404);

        $logger->view($staff, $dispute, "Opened a dispute photo ({$photo})");

        return Storage::disk(TaskService::WORK_DISK)->response($path, 'photo.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
