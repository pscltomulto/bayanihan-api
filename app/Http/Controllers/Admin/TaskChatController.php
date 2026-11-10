<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Domain\AdminSelfAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ChatLineResource;
use App\Models\AdminUser;
use App\Models\ChatMessage;
use App\Models\Task;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A task's chat transcript, every pairing's thread, open to staff only while
 * AdminGate::chatOpen holds. Each opening is a sensitive view (Q14).
 */
class TaskChatController extends Controller
{
    public function __invoke(Request $request, string $task, AdminGate $gate, AdminLogger $logger): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $model = Task::withTrashed()->where('ulid', strtolower($task))->firstOrFail();

        throw_if($gate->isInChat($staff, $model), AdminSelfAction::class);
        abort_unless($gate->chatOpen($model), 403);

        $messages = ChatMessage::query()
            ->where('task_id', $model->id)
            ->orderByDesc('id')
            ->limit(ChatLineResource::TRANSCRIPT_LIMIT)
            ->get(['ulid', 'worker_id', 'sender_id', 'type', 'body', 'flagged', 'created_at'])
            ->reverse();
        $workers = User::withTrashed()->whereKey($messages->pluck('worker_id')->unique())->pluck('display_name', 'id');

        $logger->view($staff, $model, 'Opened the task chat');

        return Inertia::render('Admin/Tasks/Chat', [
            'task' => ['ulid' => $model->ulid, 'title' => $model->title, 'status' => $model->status->value],
            'messages' => $messages->map(fn (ChatMessage $message) => (new ChatLineResource($message, $model->poster_id))->resolve($request) + [
                'pairing' => $workers->get($message->worker_id),
            ])->values()->all(),
        ]);
    }
}
