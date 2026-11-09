<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\StreamsWorkPhotos;
use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a dispute's evidence photo (by its ulid) or the task's start and
 * proof photos to staff. Each photo opened is a sensitive view (Q14).
 */
class DisputePhotoController extends Controller
{
    use StreamsWorkPhotos;

    public function __invoke(Request $request, Dispute $dispute, string $photo, AdminGate $gate, AdminLogger $logger): StreamedResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $gate->assertNotSelf($staff, $dispute);

        $path = $this->workPhotoPath($dispute->task_id, $photo)
            ?? DisputeEvidence::query()->where('dispute_id', $dispute->id)->where('ulid', $photo)->value('path');

        abort_if(! is_string($path), 404);

        $logger->view($staff, $dispute, "Opened a dispute photo ({$photo})");

        return $this->streamWorkPhoto($path);
    }
}
