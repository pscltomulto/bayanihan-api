<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Enums\NotificationKind;
use App\Enums\TaskStatus;
use App\Events\ChatMessageSent;
use App\Exceptions\Domain\ChatLocked;
use App\Exceptions\Domain\ChatNotOpen;
use App\Exceptions\Domain\ContentBlocked;
use App\Models\ChatMessage;
use App\Models\Task;
use App\Models\User;
use App\Notifications\NewChatMessage;
use App\Support\JpegImage;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The task chat (decision 0006): one thread per pairing of the poster with a
 * worker (chat_messages.worker_id), masked and keyword-filtered like the
 * application messages, broadcast on task.{ulid}.{worker ulid} after commit. Sending stops
 * timers.chat_lock_days after the task ended; reading never does.
 */
class ChatService
{
    public const BODY_MAX = 1000;

    public const IMAGE_DISK = 'chat';

    public const IMAGE_MAX_SIDE = 1600;

    private const MASK_HISTORY = 3;

    public function __construct(
        private readonly ContactMasker $masker,
        private readonly ModerationFilter $moderation,
    ) {}

    /**
     * A text or image message from the poster or the current worker. An image
     * is re-encoded and written before the transaction and deleted on any
     * failure. The other party is told after commit, without the text.
     */
    public function post(User $sender, Task $task, ?string $body, ?UploadedFile $image): ChatMessage
    {
        $path = null;

        try {
            if ($image !== null) {
                $path = "chat/{$task->ulid}/".Str::random(40).'.jpg';

                if (! Storage::disk(self::IMAGE_DISK)->put($path, JpegImage::reencode($image, 'image', self::IMAGE_MAX_SIDE))) {
                    throw new RuntimeException('The image could not be stored.');
                }
            }

            return DB::transaction(fn (): ChatMessage => $this->insert($sender, $task, $body, $path), 3);
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk(self::IMAGE_DISK)->delete($path);
            }

            throw $e;
        }
    }

    /**
     * A message from the app in the current pairing, written inside the
     * caller's transaction so it commits or rolls back with the status change.
     */
    public function system(Task $task, string $body): ChatMessage
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('ChatService::system() must run inside the caller transaction.');
        }

        if ($task->worker_id === null) {
            throw new LogicException('A system message needs the task worker of the pairing.');
        }

        $message = (new ChatMessage)->forceFill([
            'task_id' => $task->id,
            'worker_id' => $task->worker_id,
            'sender_id' => null,
            'type' => ChatMessageType::System,
            'body' => $body,
            'flagged' => false,
        ]);
        $message->save();

        $this->broadcastAfterCommit($message, $task);

        return $message;
    }

    /**
     * Move the caller's read marker forward to $upToUlid (or the newest
     * message of the pairing); it never moves back. The caller's unread
     * new_message notifications of the task are marked read. Returns the
     * unread count.
     *
     * @throws ValidationException on up_to when the message is not of this pairing
     */
    public function markRead(User $user, Task $task, ?string $upToUlid): int
    {
        $messages = ChatMessage::query()->where('task_id', $task->id)->where('worker_id', $task->worker_id);
        $target = $upToUlid === null
            ? (clone $messages)->max('id')
            : ((clone $messages)->where('ulid', $upToUlid)->value('id')
                ?? throw ValidationException::withMessages(['up_to' => 'The message is not part of this chat.']));

        DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
            ->where('type', NotificationKind::NewMessage->value)->whereNull('read_at')
            ->where('data->task_ulid', $task->ulid)
            ->update(['read_at' => now()]);

        if ($target !== null) {
            DB::statement(
                'INSERT INTO chat_reads (task_id, user_id, last_read_message_id, updated_at) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE updated_at = IF(COALESCE(last_read_message_id, 0) < VALUES(last_read_message_id), VALUES(updated_at), updated_at),
                 last_read_message_id = GREATEST(COALESCE(last_read_message_id, 0), VALUES(last_read_message_id))',
                [$task->id, $user->id, (int) $target, now()],
            );
        }

        return $this->unreadCount($user, $task);
    }

    /**
     * Messages of the current pairing from the other party after the caller's read marker.
     */
    public function unreadCount(User $user, Task $task): int
    {
        $lastRead = (int) DB::table('chat_reads')->where('task_id', $task->id)->where('user_id', $user->id)->value('last_read_message_id');

        return ChatMessage::query()
            ->where('task_id', $task->id)->where('worker_id', $task->worker_id)
            ->where('id', '>', $lastRead)
            ->whereNotNull('sender_id')->where('sender_id', '<>', $user->id)
            ->count();
    }

    /**
     * When sending stops: the end of the task plus timers.chat_lock_days. Null
     * while the task has not ended, and while it is disputed.
     */
    public function lockedAt(Task $task): ?CarbonImmutable
    {
        $endedAt = $task->completed_at ?? $task->cancelled_at;

        if ($task->status === TaskStatus::Disputed || $endedAt === null) {
            return null;
        }

        return CarbonImmutable::instance($endedAt)->addDays((int) Settings::get('timers.chat_lock_days'));
    }

    private function insert(User $sender, Task $task, ?string $body, ?string $imagePath): ChatMessage
    {
        $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

        if ($task->worker_id === null) {
            throw new ChatNotOpen;
        }

        $lockedAt = $this->lockedAt($task);

        if ($lockedAt !== null && ! $lockedAt->isFuture()) {
            throw new ChatLocked($lockedAt->utc()->toIso8601ZuluString());
        }

        if (! in_array($sender->id, [$task->poster_id, $task->worker_id], true)) {
            throw new AuthorizationException;
        }

        $flagged = false;

        if ($body !== null) {
            $verdict = $this->moderation->check(['body' => $body]);

            if ($verdict->action === ModerationResult::BLOCK) {
                throw new ContentBlocked(['body']);
            }

            /** @var list<string> $previous */
            $previous = ChatMessage::query()
                ->where('task_id', $task->id)->where('worker_id', $task->worker_id)
                ->where('sender_id', $sender->id)->whereNotNull('body')
                ->orderByDesc('id')->limit(self::MASK_HISTORY)->pluck('body')->reverse()->values()->all();
            // A placeholder can be longer than what it hides, so the masked text is cut to the column.
            $masked = mb_substr($this->masker->maskAcross($previous, $body), 0, self::BODY_MAX);
            $flagged = $masked !== $body || $verdict->action === ModerationResult::REVIEW;
            $body = $masked;
        }

        $recipient = User::withTrashed()->findOrFail($sender->id === $task->poster_id ? $task->worker_id : $task->poster_id);
        $firstUnread = $this->unreadCount($recipient, $task) === 0;

        $message = (new ChatMessage)->forceFill([
            'task_id' => $task->id,
            'worker_id' => $task->worker_id,
            'sender_id' => $sender->id,
            'type' => $imagePath === null ? ChatMessageType::Text : ChatMessageType::Image,
            'body' => $body,
            'image_path' => $imagePath,
            'flagged' => $flagged,
        ]);
        $message->save();

        $this->broadcastAfterCommit($message, $task);
        $recipient->notify(new NewChatMessage($task->ulid, $task->title, $firstUnread));

        return $message;
    }

    private function broadcastAfterCommit(ChatMessage $message, Task $task): void
    {
        DB::afterCommit(fn () => event(new ChatMessageSent($message, $task)));
    }
}
