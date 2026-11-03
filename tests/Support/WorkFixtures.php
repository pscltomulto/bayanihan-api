<?php

namespace Tests\Support;

use App\Enums\ChatMessageType;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Models\ChatMessage;
use App\Models\Device;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Services\LedgerAuditor;
use App\Services\Push\FakePushSender;
use App\Services\Push\PushMessage;
use App\Services\Push\PushSender;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

/**
 * Test-only setup for the Phase 6 work, chat and notification tests.
 *
 * State a test is not about (a started task, a submitted proof, a chat
 * history) is built with plain inserts and updates, never with the services
 * under test. Expected distances use TaskFixtures::haversine, expected
 * balances are computed from the fee rule (5%, minimum 10), never read back
 * from the code under test.
 *
 * Pushes are captured by a FakePushSender bound as the PushSender instance.
 * Its contract, as these tests read it: sent() returns every send in order as
 * a list of ['token' => fcm_token, 'user_id' => device owner, 'message' =>
 * PushMessage], where PushMessage exposes the readonly title, body, data
 * (array<string, string>) and collapseKey the plan names.
 */
final class WorkFixtures
{
    /** The work block of a task: the poster and the current worker only. */
    public const WORK_KEYS = ['note', 'before_photos', 'after_photos'];

    public const WORK_PHOTO_KEYS = ['url', 'sort'];

    /** The check-in block of a task: the poster only. */
    public const CHECKIN_KEYS = ['start_distance_m', 'proof_distance_m', 'flagged'];

    /** from: poster | worker | system */
    public const CHAT_MESSAGE_KEYS = ['ulid', 'from', 'type', 'body', 'image_url', 'created_at'];

    public const CHAT_META_KEYS = ['next_cursor', 'per_page', 'unread_count', 'locked_at'];

    public const NOTIFICATION_KEYS = ['id', 'kind', 'title', 'body', 'task_ulid', 'reason', 'standing', 'read_at', 'created_at'];

    public const NOTIFICATION_META_KEYS = ['next_cursor', 'per_page', 'unread_count'];

    public const FORBIDDEN_KEYS = ['id', 'task_id', 'sender_id', 'worker_id', 'image_path', 'path', 'flagged', 'start_location', 'proof_location', 'lat', 'lng', 'standing_band', 'version', 'notifiable_id'];

    /**
     * FORBIDDEN_KEYS for a Task resource: lat/lng are legal there (approx_location, and
     * location for those allowed the pin) and flagged is a key of the poster's checkin block.
     */
    public const TASK_FORBIDDEN_KEYS = ['id', 'task_id', 'sender_id', 'worker_id', 'image_path', 'path', 'start_location', 'proof_location', 'standing_band', 'version', 'notifiable_id', 'proof_note'];

    /** Route names (without the api.v1. prefix) of the Phase 6 endpoints. */
    public const ROUTES = [
        'tasks.start', 'tasks.proof', 'tasks.confirm', 'tasks.messages.index', 'tasks.messages.store', 'tasks.messages.read',
        'me.notifications.index', 'me.notifications.read', 'tasks.work-photos.show', 'tasks.messages.image',
    ];

    private static ?FakePushSender $push = null;

    /**
     * Boot the Phase 5 fixtures, fail unless the named Phase 6 routes exist,
     * fake the private work and chat disks and capture pushes.
     */
    public static function boot(string ...$routes): FakePushSender
    {
        A::boot(...$routes);
        Storage::fake('proofs');
        Storage::fake('chat');

        return self::fakePush();
    }

    public static function fakePush(): FakePushSender
    {
        config(['bayanihan.push.driver' => 'fake']);
        self::$push = new FakePushSender;
        app()->instance(PushSender::class, self::$push);

        return self::$push;
    }

    /**
     * Pushes sent so far, optionally only those to one user's devices.
     *
     * @return Collection<int, array{token: string, user_id: int, message: PushMessage}>
     */
    public static function pushes(User|int|null $user = null): Collection
    {
        $sent = collect((self::$push ?? throw new \LogicException('Call WorkFixtures::boot() first.'))->sent());

        if ($user === null) {
            return $sent->values();
        }

        $id = $user instanceof User ? $user->id : $user;

        return $sent->filter(fn (array $push) => (int) $push['user_id'] === $id)->values();
    }

    /**
     * Push kinds (data.kind) to a user, in send order.
     *
     * @return list<string>
     */
    public static function pushKinds(User|int $user): array
    {
        return self::pushes($user)->map(fn (array $push) => $push['message']->data['kind'] ?? null)->values()->all();
    }

    /**
     * @return Collection<int, Device>
     */
    public static function devices(User $user, int $count = 2): Collection
    {
        return Device::factory()->count($count)->create(['user_id' => $user->id]);
    }

    // --- settings -----------------------------------------------------------------------

    public static function setSetting(string $group, string $key, mixed $value): void
    {
        $setting = Setting::query()->findOrFail($group);
        $setting->forceFill(['value' => [$key => $value] + $setting->value])->save();
        Settings::flush();
    }

    // --- tasks in each state, built with plain updates -----------------------------------

    /**
     * An assigned task with its points locked through WalletService.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function assigned(User $poster, User $worker, array $attributes = []): Task
    {
        [$task] = A::assigned($poster, $worker, $attributes + ['proof_photos_required' => false]);

        return $task;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function started(User $poster, User $worker, array $attributes = []): Task
    {
        $task = self::assigned($poster, $worker, $attributes);
        DB::table('tasks')->where('id', $task->id)->update(['status' => TaskStatus::InProgress->value, 'started_at' => now(), 'version' => DB::raw('version + 1')]);

        return $task->fresh();
    }

    /**
     * A task whose proof was submitted now, auto-releasing after $hours.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function proofSubmitted(User $poster, User $worker, array $attributes = [], int $hours = 24): Task
    {
        $task = self::started($poster, $worker, $attributes);
        DB::table('tasks')->where('id', $task->id)->update([
            'status' => TaskStatus::ProofSubmitted->value,
            'proof_submitted_at' => now(),
            'auto_release_at' => now()->addHours($hours),
            'version' => DB::raw('version + 1'),
        ]);

        return $task->fresh();
    }

    /**
     * A proof-submitted task whose auto-release time has passed.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function due(User $poster, User $worker, array $attributes = []): Task
    {
        $task = self::proofSubmitted($poster, $worker, $attributes);
        DB::table('tasks')->where('id', $task->id)->update([
            'proof_submitted_at' => now()->subHours(25),
            'auto_release_at' => now()->subHour(),
        ]);

        return $task->fresh();
    }

    /**
     * A task completed $daysAgo days ago (plain update, no payout): for chat lock and pin tests.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function completedAgo(User $poster, User $worker, int|float $daysAgo, array $attributes = []): Task
    {
        $task = self::proofSubmitted($poster, $worker, $attributes);
        $at = now()->subMinutes((int) round($daysAgo * 24 * 60));
        DB::table('tasks')->where('id', $task->id)->update([
            'status' => TaskStatus::Completed->value, 'completed_at' => $at, 'completed_by' => 'poster', 'version' => DB::raw('version + 1'),
        ]);

        return $task->fresh();
    }

    /**
     * Two funded users, the poster and the worker, with the given standings.
     *
     * @return array{0: User, 1: User}
     */
    public static function pair(int $posterStanding = 100, int $workerStanding = 100): array
    {
        $poster = T::poster(1000);
        A::setStanding($poster, $posterStanding);
        $worker = A::worker(standing: $workerStanding);

        return [$poster->fresh(), $worker];
    }

    // --- rows built directly -----------------------------------------------------------

    /**
     * A chat message of the current pairing, inserted directly.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function chat(Task $task, ?User $sender, ?string $body = 'Salamat po!', array $attributes = []): ChatMessage
    {
        $id = DB::table('chat_messages')->insertGetId($attributes + [
            'ulid' => (string) Str::ulid(),
            'task_id' => $task->id,
            'worker_id' => $task->worker_id,
            'sender_id' => $sender?->id,
            'type' => $sender === null ? ChatMessageType::System->value : ChatMessageType::Text->value,
            'body' => $body,
            'image_path' => null,
            'flagged' => false,
            'created_at' => now(),
        ]);

        return ChatMessage::query()->findOrFail($id);
    }

    /**
     * Stored work photos of a kind, with files on the proofs disk.
     *
     * @return list<TaskPhoto>
     */
    public static function workPhotos(Task $task, TaskPhotoKind $kind, int $count): array
    {
        $folder = $kind === TaskPhotoKind::Before ? 'before' : 'after';
        $photos = [];

        for ($sort = 0; $sort < $count; $sort++) {
            $path = "proofs/{$task->ulid}/{$folder}/".Str::random(40).'.jpg';
            Storage::disk('proofs')->put($path, ImageFixtures::jpegBytes(ImageFixtures::markedImage()));
            $photos[] = TaskPhoto::query()->forceCreate(['task_id' => $task->id, 'kind' => $kind, 'path' => $path, 'sort' => $sort]);
        }

        return $photos;
    }

    /**
     * @return list<UploadedFile>
     */
    public static function photos(int $count): array
    {
        return array_map(fn (int $i) => ImageFixtures::fakeJpeg(160, 120, "work-{$i}.jpg"), $count === 0 ? [] : range(1, $count));
    }

    // --- check-in points -----------------------------------------------------------------

    /**
     * A point $meters from the exact pin at the bearing, as [lat, lng].
     *
     * @return array{0: float, 1: float}
     */
    public static function nearPin(float $meters, float $bearing = 90): array
    {
        return T::destination(T::PIN_LAT, T::PIN_LNG, $meters, $bearing);
    }

    /**
     * The distance a server should store for a check-in at that point, to the metre.
     */
    public static function expectedDistance(float $lat, float $lng): int
    {
        return (int) round(T::haversine(T::PIN_LAT, T::PIN_LNG, $lat, $lng));
    }

    /**
     * The strings a check-in point would leave in a response if it leaked.
     *
     * @return list<string>
     */
    public static function coordinateStrings(float $lat, float $lng): array
    {
        return [sprintf('%.5f', $lat), sprintf('%.5f', $lng)];
    }

    // --- requests ------------------------------------------------------------------------

    /**
     * A multipart POST (photos travel as files), always answering JSON.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public static function multipart(User $user, string $uri, array $data = [], array $headers = []): TestResponse
    {
        app('auth')->forgetGuards();

        return test()->withToken(AuthFixtures::token($user))->post($uri, $data, ['Accept' => 'application/json'] + $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function start(User $worker, Task|string $task, array $body = []): TestResponse
    {
        return self::multipart($worker, '/api/v1/tasks/'.self::ulid($task).'/start', $body);
    }

    /**
     * Start with a check-in $meters from the pin.
     *
     * @param  array<string, mixed>  $body
     */
    public static function startNear(User $worker, Task|string $task, float $meters = 40, array $body = []): TestResponse
    {
        [$lat, $lng] = self::nearPin($meters);

        return self::start($worker, $task, $body + ['lat' => $lat, 'lng' => $lng]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function proof(User $worker, Task|string $task, array $body = []): TestResponse
    {
        return self::multipart($worker, '/api/v1/tasks/'.self::ulid($task).'/proof', $body);
    }

    public static function confirm(User $poster, Task|string $task, ?string $key = null): TestResponse
    {
        return self::multipart($poster, '/api/v1/tasks/'.self::ulid($task).'/confirm', [], $key === null ? [] : ['Idempotency-Key' => $key]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function send(User $sender, Task|string $task, array $body): TestResponse
    {
        return self::multipart($sender, '/api/v1/tasks/'.self::ulid($task).'/messages', $body);
    }

    public static function say(User $sender, Task|string $task, string $body): TestResponse
    {
        return A::call($sender, 'POST', '/api/v1/tasks/'.self::ulid($task).'/messages', ['body' => $body]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function messages(User $viewer, Task|string $task, array $query = []): TestResponse
    {
        return A::call($viewer, 'GET', '/api/v1/tasks/'.self::ulid($task).'/messages', $query);
    }

    public static function markRead(User $viewer, Task|string $task, ?string $upTo = null): TestResponse
    {
        return A::call($viewer, 'POST', '/api/v1/tasks/'.self::ulid($task).'/messages/read', $upTo === null ? [] : ['up_to' => $upTo]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function notifications(User $user, array $query = []): TestResponse
    {
        return A::call($user, 'GET', '/api/v1/me/notifications', $query);
    }

    /**
     * @param  list<string>|null  $ids
     */
    public static function readNotifications(User $user, ?array $ids = null): TestResponse
    {
        return A::call($user, 'POST', '/api/v1/me/notifications/read', $ids === null ? [] : ['ids' => $ids]);
    }

    public static function show(User $viewer, Task|string $task): TestResponse
    {
        return T::get($viewer, '/api/v1/tasks/'.self::ulid($task));
    }

    public static function ulid(Task|string $task): string
    {
        return is_string($task) ? $task : $task->ulid;
    }

    // --- reads and assertions ------------------------------------------------------------

    /**
     * @return object user_stats row
     */
    public static function stats(User|int $user): object
    {
        return DB::table('user_stats')->where('user_id', $user instanceof User ? $user->id : $user)->first();
    }

    public static function categoryDone(User|int $user, ?int $categoryId = null): ?int
    {
        $value = DB::table('user_category_stats')
            ->where('user_id', $user instanceof User ? $user->id : $user)
            ->where('category_id', $categoryId ?? T::category()->id)
            ->value('completed_count');

        return $value === null ? null : (int) $value;
    }

    public static function settleGroups(Task $task): int
    {
        return DB::table('ledger_entries')->where('idempotency_key', 'like', "settle:task:{$task->id}:%")->distinct()->count('group_ulid');
    }

    /**
     * Every ledger group of the task sums to zero.
     */
    public static function assertGroupsBalanced(Task $task): void
    {
        $sums = DB::table('ledger_entries')->where('task_id', $task->id)->groupBy('group_ulid')->selectRaw('group_ulid, SUM(amount) AS total')->pluck('total', 'group_ulid');

        foreach ($sums as $group => $total) {
            expect((int) $total)->toBe(0, "ledger group {$group} does not sum to zero");
        }
    }

    public static function assertLedgerClean(): void
    {
        expect(app(LedgerAuditor::class)->check())->toBe([]);
    }

    /**
     * Notification kinds of a user, oldest first.
     *
     * @return list<string>
     */
    public static function noticeKinds(User|int $user): array
    {
        return DB::table('notifications')->where('notifiable_id', $user instanceof User ? $user->id : $user)
            ->orderBy('created_at')->orderBy('id')->pluck('type')->all();
    }

    /**
     * No forbidden key anywhere, no exact-pin string (unless allowed), and none of the extra strings.
     *
     * @param  list<string>  $extra
     * @param  list<string>  $keys
     */
    public static function assertPrivate(TestResponse $response, array $extra = [], bool $pinAllowed = false, array $keys = self::FORBIDDEN_KEYS): void
    {
        $content = (string) $response->getContent();

        if (! $pinAllowed) {
            T::assertNoExactPin($response);
        }

        foreach ($extra as $secret) {
            expect($content)->not->toContain($secret);
        }

        if ($content !== '') {
            A::assertNoKeys((array) $response->json(), $keys);
        }
    }
}
