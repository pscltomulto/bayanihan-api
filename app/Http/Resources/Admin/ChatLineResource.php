<?php

namespace App\Http\Resources\Admin;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ChatMessage $resource
 */
class ChatLineResource extends JsonResource
{
    public const TRANSCRIPT_LIMIT = 1000;

    public function __construct(ChatMessage $resource, private readonly int $posterId)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $image = $this->resource->type === ChatMessageType::Image;

        return [
            'ulid' => $this->resource->ulid,
            'side' => match (true) {
                $this->resource->sender_id === null => 'system',
                $this->resource->sender_id === $this->posterId => 'poster',
                default => 'worker',
            },
            'body' => $image ? null : $this->resource->body,
            'image' => $image,
            'flagged' => $this->resource->flagged,
            'created_at' => $this->resource->created_at->toIso8601ZuluString(),
        ];
    }
}
