<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ChatMessageListRequest;
use App\Http\Requests\Api\V1\ReadChatMessagesRequest;
use App\Http\Requests\Api\V1\StoreChatMessageRequest;
use App\Http\Resources\V1\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Task;
use App\Models\User;
use App\Queries\PageCursor;
use App\Services\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * @group Chat
 */
class TaskMessageController extends Controller
{
    public const CURSOR_SCOPE = 'task.messages';

    /**
     * List the task chat
     *
     * The poster and the current worker only, newest first. Each pairing sees
     * only its own messages: a worker who dropped out loses the thread, and
     * the next worker starts with an empty one. from is poster, worker or
     * system. unread_count counts the other side's messages after your read
     * marker. locked_at is when sending stops (7 days after the task ended),
     * null while it runs; reading stays open.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @queryParam per_page integer 1 to 50, default 30. Example: 30
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"ulid": "01JBH0V3S1T5W7X9Y1Z3A5B7C9", "from": "worker", "type": "text", "body": "Andito na po ako sa gate.", "image_url": null, "created_at": "2026-11-04T01:02:00Z"}, {"ulid": "01JBH0T9P7Q3R5S7T9V1W3X5Y7", "from": "system", "type": "system", "body": "Ben started the task.", "image_url": null, "created_at": "2026-11-04T01:00:00Z"}], "meta": {"next_cursor": null, "per_page": 30, "unread_count": 1, "locked_at": null}}
     * @response 403 scenario="Open task" {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function index(ChatMessageListRequest $request, Task $task, ChatService $chat): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $perPage = $request->perPage();
        $cursor = $request->cursor();

        $query = ChatMessage::query()
            ->where('task_id', $task->id)
            ->where('worker_id', $task->worker_id)
            ->orderByDesc('id');

        if ($cursor !== null) {
            [$id] = PageCursor::decode($cursor, self::CURSOR_SCOPE, $viewer->id, 1);
            $query->where('id', '<', (int) $id);
        }

        [$messages, $next] = PageCursor::page($query, $perPage, self::CURSOR_SCOPE, $viewer->id, fn (ChatMessage $message) => [(string) $message->id]);

        return new JsonResponse([
            'data' => $messages->map(fn (ChatMessage $message) => (new ChatMessageResource($message, $task))->toArray($request))->all(),
            'meta' => [
                'next_cursor' => $next,
                'per_page' => $perPage,
                'unread_count' => $chat->unreadCount($viewer, $task),
                'locked_at' => $chat->lockedAt($task)?->utc()->toIso8601ZuluString(),
            ],
        ]);
    }

    /**
     * Send a chat message
     *
     * A text (JSON body) or one image with an optional caption (multipart).
     * Phone numbers, links, emails and social handles are hidden; only the
     * masked text is stored. The other side gets a new_message notification
     * that never holds the text. 30 messages per user per minute, 20 images
     * per user per hour.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam body string 1 to 1,000 characters; required without an image. Example: Andito na po ako sa gate.
     * @bodyParam image file A JPEG, PNG or WebP up to 5 MB. No-example
     *
     * @response 201 {"data": {"ulid": "01JBH0V3S1T5W7X9Y1Z3A5B7C9", "from": "worker", "type": "text", "body": "Text me [number hidden] po", "image_url": null, "created_at": "2026-11-04T01:02:00Z"}}
     * @response 403 {"message": "Your account is suspended.", "code": "ACCOUNT_SUSPENDED", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "The chat opens when a worker is picked.", "code": "CHAT_NOT_OPEN", "errors": {}}
     * @response 409 {"message": "This chat is closed.", "code": "CHAT_LOCKED", "errors": {"locked_at": "2026-11-11T07:00:00Z"}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["body"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreChatMessageRequest $request, Task $task, ChatService $chat): JsonResponse
    {
        /** @var User $sender */
        $sender = $request->user();
        $message = $chat->post($sender, $task, $request->messageBody(), $request->imageFile());

        return new JsonResponse(['data' => (new ChatMessageResource($message, $task))->toArray($request)], 201);
    }

    /**
     * Mark the chat read
     *
     * Moves your read marker to up_to (a message of this chat) or to the
     * newest message; it never moves back. Your unread new_message
     * notifications of this task are marked read too. 120 per user per minute.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam up_to string The ulid of the last message read. Example: 01JBH0V3S1T5W7X9Y1Z3A5B7C9
     *
     * @response 200 {"data": {"unread_count": 0}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 422 {"message": "The message is not part of this chat.", "code": "VALIDATION_FAILED", "errors": {"up_to": ["The message is not part of this chat."]}}
     */
    public function read(ReadChatMessagesRequest $request, Task $task, ChatService $chat): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();

        return new JsonResponse(['data' => ['unread_count' => $chat->markRead($viewer, $task, $request->upTo())]]);
    }

    /**
     * Show a chat image
     *
     * Served only through the 30-minute signed URL in the message. No token
     * is needed.
     *
     * @unauthenticated
     *
     * @urlParam task_ulid string required The task's ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     * @urlParam message_ulid string required The chat message's ulid. Example: 01JBH7N9Q1S3V5X7Z9B1D3F5H7
     *
     * @response 200 scenario="The JPEG" <binary>
     * @response 403 {"message": "Invalid signature.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function image(Task $task, ChatMessage $message): Response
    {
        abort_if($message->task_id !== $task->id || $message->image_path === null, 404);

        $jpeg = Storage::disk(ChatService::IMAGE_DISK)->get($message->image_path);
        abort_if($jpeg === null, 404);

        return new Response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=1800',
        ]);
    }
}
