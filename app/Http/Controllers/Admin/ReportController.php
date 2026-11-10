<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\ReportStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Http\Resources\Admin\ChatLineResource;
use App\Http\Resources\Admin\ReportResource;
use App\Models\AdminUser;
use App\Models\ChatMessage;
use App\Models\Rating;
use App\Models\Report;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\Admin\ModerationService;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    private const LIMIT = 100;

    private const TARGET_HOURS = 24;

    private const CHAT_CONTEXT = 5;

    private const TABS = [...ReportService::TYPES, 'held'];

    public function index(Request $request, AdminGate $gate): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'task';
        $items = $tab === 'held' ? $this->heldItems($staff, $gate) : $this->reportItems($staff, $gate, $tab);

        return Inertia::render('Admin/Reports/Index', [
            'tab' => $tab,
            'items' => array_slice($items, 0, self::LIMIT),
            'more' => count($items) > self::LIMIT,
        ]);
    }

    public function show(Request $request, string $type, string $target, AdminGate $gate, AdminLogger $logger): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $model = $this->target($type, $target);
        $reports = Report::query()
            ->with('reporter:id,tier')
            ->where('reportable_type', $type)
            ->where('reportable_id', $model->getKey())
            ->orderByRaw('status = ? DESC', [ReportStatus::Open->value])
            ->orderByDesc('id')
            ->get();
        $open = $reports->where('status', ReportStatus::Open)->count();
        $ownAccount = $this->isSelf($staff, $gate, $model)
            || ($staff->linked_user_id !== null && $reports->where('status', ReportStatus::Open)->contains('reporter_id', $staff->linked_user_id));
        $preview = $this->preview($model, $open > 0 && ! $ownAccount);

        if ($model instanceof ChatMessage && $preview['context'] !== null) {
            $logger->view($staff, $model, 'Opened a reported chat message');
        }

        return Inertia::render('Admin/Reports/Show', [
            'type' => $type,
            'target' => $preview,
            'reports' => $reports->map(fn (Report $report) => (new ReportResource($report, $ownAccount))->resolve($request))->values()->all(),
            'open_count' => $open,
            'own_account' => $ownAccount,
            'can' => $this->can($staff, $gate, $model, $open, $ownAccount),
        ]);
    }

    public function dismiss(ModerationReasonRequest $request, string $type, string $target, ModerationService $service): RedirectResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $count = $service->dismiss($staff, $type, $this->target($type, $target), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', $count === 1 ? 'Report dismissed.' : "{$count} reports dismissed.");
    }

    public function hide(ModerationReasonRequest $request, Task $task, ModerationService $service): RedirectResponse
    {
        $service->hideTask($this->staff($request), $task, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Task hidden from the feed.');
    }

    public function restore(ModerationReasonRequest $request, Task $task, ModerationService $service): RedirectResponse
    {
        $service->restoreTask($this->staff($request), $task, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Task restored to the feed.');
    }

    public function approve(ModerationReasonRequest $request, Task $task, ModerationService $service): RedirectResponse
    {
        $service->approveHeld($this->staff($request), $task, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Task approved into the feed.');
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }

    private function target(string $type, string $ulid): Model
    {
        return match ($type) {
            'task' => Task::withTrashed()->with(['poster', 'worker', 'category', 'barangay'])->where('ulid', $ulid)->firstOrFail(),
            'user' => User::withTrashed()->with('stats')->where('ulid', $ulid)->firstOrFail(),
            'chat_message' => ChatMessage::query()->with(['task' => fn ($query) => $query->withTrashed()])->where('ulid', $ulid)->firstOrFail(),
            'rating' => Rating::query()->with(['task' => fn ($query) => $query->withTrashed()])->where('ulid', $ulid)->firstOrFail(),
            default => abort(404),
        };
    }

    private function isSelf(AdminUser $staff, AdminGate $gate, Model $target): bool
    {
        return match (true) {
            $target instanceof Task, $target instanceof User => $gate->isSelf($staff, $target),
            $target instanceof ChatMessage => $gate->isSelf($staff, $target->task) || in_array($staff->linked_user_id, [$target->sender_id, $target->worker_id], true),
            $target instanceof Rating => $gate->isSelf($staff, $target->task) || $staff->linked_user_id === $target->from_user_id,
            default => false,
        };
    }

    /**
     * @return array<string, bool>
     */
    private function can(AdminUser $staff, AdminGate $gate, Model $target, int $open, bool $ownAccount): array
    {
        $task = $target instanceof Task && $target->deleted_at === null ? $target : null;
        $user = $target instanceof User && $target->status !== UserStatus::Closed ? $target : null;
        $hidden = $target instanceof Task && $target->moderation === TaskModeration::Hidden;

        return array_map(fn (bool $allowed) => $allowed && ! $ownAccount, [
            'approve' => $task?->moderation === TaskModeration::Held,
            'hide' => $task !== null && ! $hidden,
            'restore' => $task !== null && $hidden,
            'warn' => $user !== null && $gate->allows($staff, AdminAbility::UsersWarn),
            'suspend' => $user?->status === UserStatus::Active && $gate->allows($staff, AdminAbility::UsersSuspend),
            'dismiss' => $open > 0 && ! $hidden,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reportItems(AdminUser $staff, AdminGate $gate, string $type): array
    {
        $groups = DB::table('reports')
            ->where('reportable_type', $type)
            ->where('status', ReportStatus::Open->value)
            ->groupBy('reportable_id')
            ->selectRaw('reportable_id, COUNT(*) AS open_count, MIN(created_at) AS first_at, GROUP_CONCAT(DISTINCT reason ORDER BY reason) AS reasons')
            ->orderBy('first_at')
            ->orderBy('reportable_id')
            ->limit(self::LIMIT + 1)
            ->get();

        $ids = $groups->pluck('reportable_id')->all();
        $targets = match ($type) {
            'task' => Task::withTrashed()->whereKey($ids)->get(),
            'user' => User::withTrashed()->whereKey($ids)->get(),
            'chat_message' => ChatMessage::query()->with(['task' => fn ($query) => $query->withTrashed()])->whereKey($ids)->get(),
            default => Rating::query()->with(['task' => fn ($query) => $query->withTrashed()])->whereKey($ids)->get(),
        };
        $targets = $targets->keyBy(fn (Model $model) => $model->getKey());
        $cutoff = CarbonImmutable::now()->subHours(self::TARGET_HOURS);
        $reportedByStaff = $staff->linked_user_id === null ? collect() : Report::query()
            ->where('reportable_type', $type)
            ->where('status', ReportStatus::Open)
            ->where('reporter_id', $staff->linked_user_id)
            ->whereIn('reportable_id', $ids)
            ->pluck('reportable_id');

        return $groups->map(function (object $group) use ($staff, $gate, $type, $targets, $cutoff, $reportedByStaff): ?array {
            /** @var Model|null $target */
            $target = $targets->get($group->reportable_id);

            if ($target === null) {
                return null;
            }

            $firstAt = CarbonImmutable::parse($group->first_at, 'UTC');

            return [
                'type' => $type,
                'target_ulid' => $target->getAttribute('ulid'),
                'label' => $this->label($target),
                'count' => (int) $group->open_count,
                'reasons' => explode(',', (string) $group->reasons),
                'oldest_at' => $firstAt->toIso8601ZuluString(),
                'overdue' => $firstAt->lt($cutoff),
                'own_account' => $this->isSelf($staff, $gate, $target) || $reportedByStaff->contains($group->reportable_id),
            ];
        })->filter()->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function heldItems(AdminUser $staff, AdminGate $gate): array
    {
        $cutoff = now()->subHours(self::TARGET_HOURS);

        return Task::query()
            ->where('moderation', TaskModeration::Held)
            ->where('status', TaskStatus::Open)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::LIMIT + 1)
            ->get()
            ->map(fn (Task $task) => [
                'type' => 'task',
                'target_ulid' => $task->ulid,
                'label' => $task->title,
                'count' => 0,
                'reasons' => [],
                'oldest_at' => $task->created_at?->toIso8601ZuluString(),
                'overdue' => $task->created_at?->lt($cutoff) ?? false,
                'own_account' => $gate->isSelf($staff, $task),
            ])
            ->values()
            ->all();
    }

    private function label(Model $target): string
    {
        return match (true) {
            $target instanceof Task => $target->title,
            $target instanceof User => $target->display_name ?? 'Unnamed user',
            $target instanceof ChatMessage => "Chat message on \"{$target->task->title}\"",
            $target instanceof Rating => "{$target->stars}-star rating on \"{$target->task->title}\"",
            default => '',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(Model $target, bool $showContext): array
    {
        $person = fn (?User $user) => $user === null ? null : ['ulid' => $user->ulid, 'display_name' => $user->display_name];
        $task = fn (Task $task) => ['ulid' => $task->ulid, 'title' => $task->title];

        return match (true) {
            $target instanceof Task => [
                'ulid' => $target->ulid,
                'title' => $target->title,
                'description' => $target->description,
                'category' => $target->category?->label_en,
                'barangay' => $target->barangay?->name,
                'points' => $target->points,
                'status' => $target->status->value,
                'moderation' => $target->moderation->value,
                'removed' => $target->deleted_at !== null,
                'poster' => $person($target->poster),
                'worker' => $person($target->worker),
                'photos' => TaskPhoto::query()->where('task_id', $target->id)->where('kind', TaskPhotoKind::Task)->orderBy('sort')->pluck('path')
                    ->map(fn (string $path) => Storage::disk('public')->url($path))->values()->all(),
                'created_at' => $target->created_at?->toIso8601ZuluString(),
            ],
            $target instanceof User => [
                'ulid' => $target->ulid,
                'display_name' => $target->display_name,
                'photo_url' => $target->photo_path === null ? null : Storage::disk('public')->url($target->photo_path),
                'status' => $target->status->value,
                'tier' => $target->tier->value,
                'standing' => $target->stats?->standing,
                'reports_received' => $target->stats?->reports_received,
                'joined_at' => $target->created_at?->toIso8601ZuluString(),
            ],
            $target instanceof ChatMessage => [
                'ulid' => $target->ulid,
                'task' => $task($target->task),
                'message' => (new ChatLineResource($target, $target->task->poster_id))->resolve(),
                'context' => $showContext ? $this->chatContext($target) : null,
            ],
            $target instanceof Rating => [
                'ulid' => $target->ulid,
                'task' => $task($target->task),
                'stars' => $target->stars,
                'comment' => $target->comment,
                'visible' => $target->visible,
                'from' => $person(User::withTrashed()->find($target->from_user_id)),
                'to' => $person(User::withTrashed()->find($target->to_user_id)),
                'created_at' => $target->created_at->toIso8601ZuluString(),
            ],
            default => [],
        };
    }

    /**
     * The reported message with up to five messages either side, in the same
     * poster–worker thread. Shown only while a report on it is open
     * (decision 0008, Q14).
     *
     * @return list<array<string, mixed>>
     */
    private function chatContext(ChatMessage $message): array
    {
        $thread = fn () => ChatMessage::query()->where('task_id', $message->task_id)->where('worker_id', $message->worker_id);
        $before = $thread()->where('id', '<', $message->id)->orderByDesc('id')->limit(self::CHAT_CONTEXT)->get()->reverse();
        $after = $thread()->where('id', '>', $message->id)->orderBy('id')->limit(self::CHAT_CONTEXT)->get();

        return $before->push($message)->concat($after)
            ->map(fn (ChatMessage $line) => (new ChatLineResource($line, $message->task->poster_id))->resolve() + ['reported' => $line->id === $message->id])
            ->values()
            ->all();
    }
}
