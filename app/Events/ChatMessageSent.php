<?php

namespace App\Events;

use App\Http\Resources\V1\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Task;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * A new chat message on the private channel of its pairing (task and worker),
 * so a replaced worker's socket never hears the next worker's chat. The
 * payload is built when the message is stored, so the queued broadcast reads
 * nothing back.
 */
class ChatMessageSent implements ShouldBroadcast
{
    public bool $afterCommit = true;

    public readonly string $channel;

    /** @var array{ulid: string, from: string, type: string, body: string|null, image_url: string|null, created_at: string} */
    public readonly array $payload;

    public function __construct(ChatMessage $message, Task $task)
    {
        $this->channel = self::channelName($task->ulid, $message->worker()->withTrashed()->value('ulid'));
        $this->payload = (new ChatMessageResource($message, $task))->toArray();
    }

    public static function channelName(string $taskUlid, string $workerUlid): string
    {
        return "task.{$taskUlid}.{$workerUlid}";
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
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
