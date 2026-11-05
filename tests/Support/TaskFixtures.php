<?php

namespace Tests\Support;

use App\Enums\TaskStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\LedgerEntry;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Test-only setup for the Phase 4 task tests.
 *
 * One active barangay is centred on SEARCH_LAT/SEARCH_LNG (radius 800 m) and
 * every poster belongs to it, so the user factory never adds stray barangays
 * that could win the nearest-barangay lookup. Tasks made here have a known
 * exact pin (PIN_*) and an approximate point 0.002 degrees away from it
 * (about 280 m), so leak sweeps can search for the pin strings without
 * colliding with the public point. Expected distances use an independent
 * haversine, never App\Support\Geo.
 */
final class TaskFixtures
{
    public const SEARCH_LAT = 9.3068;

    public const SEARCH_LNG = 123.3054;

    public const PIN_LAT = 9.30712;

    public const PIN_LNG = 123.30891;

    public const LANDMARK = 'Blue gate beside the sari-sari store';

    public const ADDRESS = 'Purok 3, Daro';

    /** Keys of the Task resource as the poster sees it. */
    public const TASK_KEYS = [
        'ulid', 'title', 'description', 'category', 'points', 'fee', 'worker_receives', 'barangay', 'approx_location',
        'distance_km', 'deadline_at', 'status', 'moderation', 'applicant_count', 'applications_open', 'photos', 'poster',
        'my_role', 'location', 'cancel_reason', 'cancelled_at', 'created_at',
        'worker', 'my_application', 'applications_closed_reason', 'reopen_count',
        'proof_photos_required', 'started_at', 'proof_submitted_at', 'auto_release_at', 'completed_at', 'completed_by',
        'work', 'checkin', 'chat_channel',
        'dispute', 'rating', 'cancel_request', 'no_start_cancel_at',
    ];

    /**
     * Task keys only the poster may receive. worker, my_application and work are
     * always present: worker and work are null unless the viewer is the poster or
     * the accepted worker, my_application is null for the poster and for
     * non-applicants. checkin (distances to the pin) is the poster's only.
     * dispute, rating and cancel_request are always present and null except for
     * the parties (rating: a completed task only); no_start_cancel_at is the
     * poster's only and null unless the task is assigned (Phase 7).
     */
    public const POSTER_ONLY_KEYS = ['moderation', 'cancel_reason', 'cancelled_at', 'location', 'applications_closed_reason', 'reopen_count', 'checkin', 'no_start_cancel_at'];

    /** Keys of the TaskCard resource (feed). */
    public const CARD_KEYS = [
        'ulid', 'title', 'category', 'points', 'barangay', 'approx_location', 'distance_km', 'deadline_at',
        'applicant_count', 'applications_open', 'cover_photo_url', 'poster', 'is_mine', 'created_at',
    ];

    public const POSTER_BLOCK_KEYS = ['ulid', 'display_name', 'photo_url', 'verified', 'rating_avg', 'rating_count'];

    /** Strings no response may contain unless the viewer may see the exact pin. */
    public const SECRET_STRINGS = ['9.30712', '123.30891', '9.3071', '123.3089', self::LANDMARK, self::ADDRESS];

    private static ?Barangay $barangay = null;

    private static ?Category $category = null;

    /**
     * Seed settings and the platform wallet, fake the public disk, and create
     * the home barangay and an active category.
     */
    public static function boot(): void
    {
        WalletFixtures::boot();
        Storage::fake('public');
        self::flushModerationCache();

        self::$barangay = Barangay::factory()->create([
            'key' => 'daro', 'name' => 'Daro', 'center' => new Point(self::SEARCH_LAT, self::SEARCH_LNG, 4326), 'radius_m' => 800,
        ]);
        self::$category = Category::factory()->create(['key' => 'car_wash', 'label_en' => 'Car wash', 'icon' => 'local_car_wash']);
    }

    /**
     * The filter caches the word list in the process, and a rolled-back test never
     * fires the model events that flush it; saving and deleting a word does.
     */
    public static function flushModerationCache(): void
    {
        ModerationWord::factory()->create()->delete();
    }

    /**
     * Decrypt a page cursor: base64url of the Crypt payload (decision 0005, fix round 2).
     */
    public static function openCursor(string $cursor): string
    {
        $standard = strtr($cursor, '-_', '+/');

        return Crypt::decryptString($standard.str_repeat('=', (4 - strlen($standard) % 4) % 4));
    }

    /**
     * Encrypt a page cursor payload the way PageCursor does, with $encrypter.
     */
    public static function sealCursor(string $payload, Encrypter $encrypter): string
    {
        return rtrim(strtr($encrypter->encryptString($payload), '+/', '-_'), '=');
    }

    /**
     * boot(), then fail unless the named routes (without the api.v1. prefix) exist.
     * A missing route answers 404 NOT_FOUND, which would let the 404 tests pass
     * against nothing.
     */
    public static function bootApi(string ...$routes): void
    {
        self::boot();

        foreach ($routes as $route) {
            expect(Route::has("api.v1.{$route}"))->toBeTrue("Route api.v1.{$route} is not defined");
        }
    }

    public static function barangay(): Barangay
    {
        return self::$barangay ?? throw new LogicException('Call TaskFixtures::boot() first.');
    }

    public static function category(): Category
    {
        return self::$category ?? throw new LogicException('Call TaskFixtures::boot() first.');
    }

    /**
     * A poster in the home barangay. Tier 0 has no profile; funds are credited
     * through a paid cash-in.
     */
    public static function poster(int $funds = 1000, int $tier = 1): User
    {
        $user = match ($tier) {
            0 => User::factory()->create(['barangay_id' => self::barangay()->id]),
            2 => User::factory()->tier2()->create(['barangay_id' => self::barangay()->id]),
            default => User::factory()->tier1()->create(['barangay_id' => self::barangay()->id]),
        };

        if ($funds > 0) {
            WalletFixtures::fund($user, $funds);
        }

        return $user;
    }

    /**
     * A user who only reads (no funds needed).
     */
    public static function viewer(): User
    {
        return self::poster(0);
    }

    /**
     * A valid POST /tasks body for the home barangay. The pin is PIN_LAT/PIN_LNG.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function payload(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Hugas ng kotse sa Rizal Boulevard',
            'description' => 'Isang sedan, labas lang. May tubig at sabon dito.',
            'category' => 'car_wash',
            'points' => 300,
            'deadline_at' => self::deadline(2),
            'lat' => self::PIN_LAT,
            'lng' => self::PIN_LNG,
            'location_source' => 'gps',
            'landmark' => self::LANDMARK,
            'address_text' => self::ADDRESS,
        ];
    }

    /**
     * A deadline $days days ahead at 09:00 UTC, the same string all day, so a
     * replayed request can repeat it exactly.
     */
    public static function deadline(int $days): string
    {
        return now()->addDays($days)->utc()->startOfDay()->addHours(9)->toIso8601ZuluString();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function post(User $user, array $payload, ?string $key = null): TestResponse
    {
        app('auth')->forgetGuards();

        return test()->withToken(AuthFixtures::token($user))
            ->postJson('/api/v1/tasks', $payload, ['Idempotency-Key' => $key ?? 'key-'.bin2hex(random_bytes(8))]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function get(User $user, string $uri, array $query = []): TestResponse
    {
        app('auth')->forgetGuards();

        return test()->withToken(AuthFixtures::token($user))
            ->getJson($uri.($query === [] ? '' : '?'.http_build_query($query)));
    }

    public static function cancel(User $user, Task|string $task): TestResponse
    {
        app('auth')->forgetGuards();

        return test()->withToken(AuthFixtures::token($user))
            ->postJson('/api/v1/tasks/'.($task instanceof Task ? $task->ulid : $task).'/cancel');
    }

    /**
     * An open, clean task with the known exact pin and landmark, built directly
     * (no points locked). Attributes override the task columns.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $location  task_locations columns
     */
    public static function task(User $poster, array $attributes = [], array $location = []): Task
    {
        $points = $attributes['points'] ?? 300;

        $task = Task::factory()->create($attributes + [
            'poster_id' => $poster->id,
            'barangay_id' => self::barangay()->id,
            'category_id' => self::category()->id,
            'points' => $points,
            'fee' => WalletFixtures::fees()->taskFee($points),
            'approx_location' => new Point(self::PIN_LAT + 0.002, self::PIN_LNG - 0.002, 4326),
        ]);

        TaskLocation::factory()->create($location + [
            'task_id' => $task->id,
            'location' => new Point(self::PIN_LAT, self::PIN_LNG, 4326),
            'landmark' => self::LANDMARK,
            'address_text' => self::ADDRESS,
            'hidden_at' => null,
        ]);

        return $task->fresh();
    }

    /**
     * A task of a funded poster whose points are locked through the real WalletService.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function lockedTask(?User $poster = null, int $points = 300, array $attributes = []): Task
    {
        $poster ??= self::poster($points + 700);
        $task = self::task($poster, ['points' => $points] + $attributes);
        WalletFixtures::service()->lockForTask($task);

        return $task->fresh();
    }

    /**
     * A task with an accepted worker in the given status.
     *
     * @param  array<string, mixed>  $location  task_locations columns
     */
    public static function assignedTask(User $poster, User $worker, TaskStatus $status = TaskStatus::Assigned, array $location = []): Task
    {
        return self::task($poster, [
            'worker_id' => $worker->id,
            'status' => $status,
            'applications_open' => false,
        ], $location);
    }

    /**
     * An open task whose approximate point is $km kilometres from the search
     * point at the given compass bearing.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function taskAt(float $km, int $bearing = 0, array $attributes = [], ?User $poster = null): Task
    {
        $poster ??= self::viewer();
        [$lat, $lng] = self::destination(self::SEARCH_LAT, self::SEARCH_LNG, $km * 1000, $bearing);

        return self::task($poster, $attributes + ['approx_location' => new Point($lat, $lng, 4326)]);
    }

    /**
     * Great-circle destination point (spherical earth, R = 6,371,008.8 m).
     *
     * @return array{0: float, 1: float} lat, lng in degrees
     */
    public static function destination(float $lat, float $lng, float $meters, float $bearingDeg): array
    {
        $d = $meters / 6_371_008.8;
        $b = deg2rad($bearingDeg);
        $lat1 = deg2rad($lat);
        $lat2 = asin(sin($lat1) * cos($d) + cos($lat1) * sin($d) * cos($b));
        $lng2 = deg2rad($lng) + atan2(sin($b) * sin($d) * cos($lat1), cos($d) - sin($lat1) * sin($lat2));

        return [rad2deg($lat2), rad2deg($lng2)];
    }

    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $a = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 6_371_008.8 * asin(sqrt($a));
    }

    /**
     * Metres between the task's stored exact pin and approximate point, measured by MySQL.
     */
    public static function approxOffsetMeters(Task $task): float
    {
        $row = DB::selectOne(
            'SELECT ST_Distance_Sphere(t.approx_location, l.location) AS d FROM tasks t JOIN task_locations l ON l.task_id = t.id WHERE t.id = ?',
            [$task->id],
        );

        return (float) $row->d;
    }

    /**
     * Assert the raw response body holds none of the exact-pin strings.
     */
    public static function assertNoExactPin(TestResponse $response): void
    {
        $body = (string) $response->getContent();

        foreach (self::SECRET_STRINGS as $secret) {
            expect($body)->not->toContain($secret);
        }

        expect($body)->not->toContain('create_key');
    }

    /**
     * Assert every item of a task list has exactly these keys.
     *
     * @param  list<string>  $keys
     */
    public static function assertItemKeys(TestResponse $response, array $keys): void
    {
        $items = $response->json('data');
        expect($items)->not->toBeEmpty();

        foreach ($items as $item) {
            expect(array_keys($item))->toEqualCanonicalizing($keys);
        }
    }

    /**
     * Ledger rows of a task for one type, in insertion order, as [wallet_user_id, bucket, amount].
     *
     * @return list<array{0: int, 1: string, 2: int}>
     */
    public static function ledgerLegs(Task $task, string $type): array
    {
        return LedgerEntry::query()->where('task_id', $task->id)->where('type', $type)->orderBy('id')->get()
            ->map(fn ($e) => [(int) $e->wallet_user_id, $e->bucket->value, $e->amount])->all();
    }

    public static function ledgerGroups(Task $task, string $type): int
    {
        return LedgerEntry::query()->where('task_id', $task->id)->where('type', $type)->distinct()->count('group_ulid');
    }
}
