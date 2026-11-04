<?php

namespace App\Http\Resources\V1;

use App\Enums\NotificationKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * One row of the caller's notifications. The id is the notification's UUID;
 * reason and standing belong to standing_lowered only.
 *
 * @property DatabaseNotification $resource
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->resource->data;
        $kind = (string) ($data['kind'] ?? $this->resource->type);
        $isStanding = $kind === NotificationKind::StandingLowered->value;

        return [
            'id' => $this->resource->id,
            'kind' => $kind,
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            'task_ulid' => $data['task_ulid'] ?? null,
            'reason' => $isStanding ? ($data['reason'] ?? null) : null,
            'standing' => $isStanding ? ($data['standing'] ?? null) : null,
            'read_at' => $this->resource->read_at?->toIso8601ZuluString(),
            'created_at' => $this->resource->created_at?->toIso8601ZuluString(),
        ];
    }
}
