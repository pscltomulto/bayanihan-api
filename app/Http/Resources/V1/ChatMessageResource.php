<?php

namespace App\Http\Resources\V1;

use App\Models\ChatMessage;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * One chat message, also the broadcast payload. from is poster, worker or
 * system; an image is served only through a 30-minute signed URL.
 *
 * @property ChatMessage $resource
 */
class ChatMessageResource extends JsonResource
{
    public const URL_MINUTES = 30;

    public function __construct(ChatMessage $message, private readonly Task $task)
    {
        parent::__construct($message);
    }

    /**
     * @return array{ulid: string, from: string, type: string, body: string|null, image_url: string|null, created_at: string}
     */
    public function toArray(?Request $request = null): array
    {
        $message = $this->resource;

        return [
            'ulid' => $message->ulid,
            'from' => match ($message->sender_id) {
                null => 'system',
                $this->task->poster_id => 'poster',
                default => 'worker',
            },
            'type' => $message->type->value,
            'body' => $message->body,
            'image_url' => $message->image_path === null ? null : URL::temporarySignedRoute(
                'api.v1.tasks.messages.image',
                now()->addMinutes(self::URL_MINUTES),
                ['task' => $this->task->ulid, 'message' => $message->ulid],
            ),
            'created_at' => $message->created_at->toIso8601ZuluString(),
        ];
    }
}
