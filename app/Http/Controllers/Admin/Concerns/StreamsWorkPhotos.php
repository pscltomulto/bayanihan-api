<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Enums\TaskPhotoKind;
use App\Models\TaskPhoto;
use App\Services\TaskService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Work photos are named before-{sort} and proof-{sort} in console URLs and
 * streamed never cached and never through a signed URL.
 */
trait StreamsWorkPhotos
{
    private const WORK_PHOTO = '/^(before|proof)-(\d+)$/';

    private function workPhotoPath(int $taskId, string $photo): ?string
    {
        if (preg_match(self::WORK_PHOTO, $photo, $match) !== 1) {
            return null;
        }

        $path = TaskPhoto::query()
            ->where('task_id', $taskId)
            ->where('kind', TaskPhotoKind::from($match[1]))
            ->where('sort', (int) $match[2])
            ->value('path');

        return is_string($path) ? $path : null;
    }

    private function streamWorkPhoto(string $path): StreamedResponse
    {
        return Storage::disk(TaskService::WORK_DISK)->response($path, 'photo.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
