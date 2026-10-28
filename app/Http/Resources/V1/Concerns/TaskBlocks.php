<?php

namespace App\Http\Resources\V1\Concerns;

use App\Enums\Tier;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use App\Support\Geo;
use App\Support\Settings;
use Illuminate\Support\Facades\Storage;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The nested blocks shared by the task detail and the task card. Only public
 * data: the approximate point, never the exact pin.
 */
trait TaskBlocks
{
    /**
     * @return array{key: string, label: string, icon: string}
     */
    protected function categoryBlock(Task $task): array
    {
        return ['key' => $task->category->key, 'label' => $task->category->label_en, 'icon' => $task->category->icon];
    }

    /**
     * @return array{key: string, name: string}
     */
    protected function barangayBlock(Task $task): array
    {
        return ['key' => $task->barangay->key, 'name' => $task->barangay->name];
    }

    /**
     * @return array{lat: float, lng: float, radius_m: int}
     */
    protected function approxBlock(Task $task): array
    {
        return [
            'lat' => round($task->approx_location->latitude, 5),
            'lng' => round($task->approx_location->longitude, 5),
            // The point may be reused for pins up to 50 m from its anchor, so the circle grows by that much to always hold the pin.
            'radius_m' => (int) Settings::get('location.approx_offset_max_m') + TaskService::REUSE_RADIUS_M,
        ];
    }

    protected function distanceKm(Task $task, ?Point $origin): ?float
    {
        return $origin === null ? null : Geo::km(Geo::distance($origin, $task->approx_location));
    }

    /**
     * @return array{ulid: string, display_name: string|null, photo_url: string|null, verified: bool, rating_avg: string, rating_count: int}
     */
    protected function posterBlock(Task $task): array
    {
        return $this->userBlock($task->poster);
    }

    /**
     * The public block of a poster or a picked worker.
     *
     * @return array{ulid: string, display_name: string|null, photo_url: string|null, verified: bool, rating_avg: string, rating_count: int}
     */
    protected function userBlock(User $user): array
    {
        return [
            'ulid' => $user->ulid,
            'display_name' => $user->display_name,
            'photo_url' => $user->photo_path === null ? null : Storage::disk('public')->url($user->photo_path),
            'verified' => $user->tier === Tier::IdVerified,
            'rating_avg' => $user->stats->rating_avg ?? '0.0',
            'rating_count' => $user->stats->rating_count ?? 0,
        ];
    }
}
