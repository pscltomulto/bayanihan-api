<?php

namespace App\Events;

use App\Http\Resources\V1\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Task;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * A new chat message on the task's private channel. The payload is built when
 * the message is stored, so the queued broadcast reads nothing back.
 */
class ChatMessageSent implements ShouldBroadcast
{
    public bool $afterCommit = true;

    public readonly string $taskUlid;

    /** @var array{ulid: string, from: string, type: string, body: string|null, image_url: string|null, created_at: string} */
    public readonly array $payload;

    public function __construct(ChatMessage $message, Task $task)
    {
        $this->taskUlid = $task->ulid;
        $this->payload = (new ChatMessageResource($message, $task))->toArray();
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("task.{$this->taskUlid}")];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /**
     * @return array{ulid: string, from: string, type: string, body: string|null, image_url: string|null, created_at: string}
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
