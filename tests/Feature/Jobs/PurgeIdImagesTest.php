<?php

use App\Enums\VerificationStatus;
use App\Jobs\PurgeIdImages;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Phase 10 plan task 2 (Q9, D7): PurgeIdImages, daily at 03:00 Manila.
|
| Rule: verifications approved or rejected (a revoked approval included) whose
| reviewed_at <= now − timers.id_image_purge_days and images_purged_at is null:
| both files are deleted from VerificationService::DISK, then id_image_path and
| selfie_path become null and images_purged_at now() in one update guarded by
| images_purged_at IS NULL. The decision (status, reason, reviewer, reviewed_at,
| revoked_at) stays. Pending rows are never purged. A file that cannot be
| deleted leaves its row untouched for the next run and is reported once. A
| missing or non-positive setting throws instead of purging.
|
| The console answers 410 ("image removed", the existing purged state) for a
| purged image and for one whose file is missing on disk, never 500, and
| writes no sensitive_view for either.
*/

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake(VerificationService::DISK);
    $this->freezeSecond();
    $this->reviewer = AF::staff('admin');
});

/**
 * A reviewed verification with both files on the disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function reviewedIdCheck(VerificationStatus $status, ?Carbon $reviewedAt, array $attributes = [], ?User $user = null): Verification
{
    $verification = Verification::factory()->for($user ?? User::factory()->tier1()->create())->create($attributes + [
        'status' => $status,
        'reviewed_at' => $reviewedAt,
        'reviewed_by' => $reviewedAt === null ? null : test()->reviewer->id,
        'created_at' => ($reviewedAt ?? now())->copy()->subDay(),
    ]);
    Storage::disk(VerificationService::DISK)->put($verification->id_image_path, 'id-bytes');
    Storage::disk(VerificationService::DISK)->put($verification->selfie_path, 'selfie-bytes');

    return $verification;
}

function purgeIdImages(): void
{
    app()->call([new PurgeIdImages, 'handle']);
}

function assertIdImagesPurged(Verification $verification): void
{
    $row = $verification->fresh();
    Storage::disk(VerificationService::DISK)->assertMissing([$verification->id_image_path, $verification->selfie_path]);
    expect($row->id_image_path)->toBeNull()
        ->and($row->selfie_path)->toBeNull()
        ->and($row->images_purged_at?->equalTo(now()))->toBeTrue();
}

function assertIdImagesKept(Verification $verification): void
{
    $row = $verification->fresh();
    Storage::disk(VerificationService::DISK)->assertExists([$verification->id_image_path, $verification->selfie_path]);
    expect($row->id_image_path)->toBe($verification->id_image_path)
        ->and($row->selfie_path)->toBe($verification->selfie_path)
        ->and($row->images_purged_at)->toBeNull();
}

it('purges an approved check reviewed exactly 90 days ago', function () {
    $verification = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(90));

    purgeIdImages();

    assertIdImagesPurged($verification);
});

it('purges a rejected check reviewed 91 days ago', function () {
    $verification = reviewedIdCheck(VerificationStatus::Rejected, now()->subDays(91), ['reject_reason' => 'blurry']);

    purgeIdImages();

    assertIdImagesPurged($verification);
});

it('keeps a check reviewed :dataset ago', function (Closure $reviewedAt) {
    $verification = reviewedIdCheck(VerificationStatus::Approved, $reviewedAt());

    purgeIdImages();

    assertIdImagesKept($verification);
})->with([
    '89 days' => [fn () => now()->subDays(89)],
    'one second short of 90 days' => [fn () => now()->subDays(90)->addSecond()],
]);

it('never purges a pending check, however old', function () {
    $verification = reviewedIdCheck(VerificationStatus::Pending, null, ['created_at' => now()->subDays(400)]);

    purgeIdImages();

    assertIdImagesKept($verification);
});

it('purges a revoked approval 90 days after its review, not after its revocation', function () {
    $old = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(95), ['revoked_at' => now()->subDays(2)]);
    $recent = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(10), ['revoked_at' => now()->subDays(200)]);

    purgeIdImages();

    assertIdImagesPurged($old);
    assertIdImagesKept($recent);
});

it('keeps the decision: status, reason, reviewer, review time and revocation', function () {
    $rejected = reviewedIdCheck(VerificationStatus::Rejected, now()->subDays(120), ['reject_reason' => 'blurry']);
    $revoked = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(120), ['revoked_at' => now()->subDays(30)]);
    $columns = ['id', 'user_id', 'id_type', 'status', 'reject_reason', 'reviewed_by', 'reviewed_at', 'revoked_at', 'created_at'];
    $before = DB::table('verifications')->orderBy('id')->get($columns)->all();
    $users = DB::table('users')->orderBy('id')->get(['id', 'tier', 'legal_name', 'birth_date', 'status'])->all();

    purgeIdImages();

    expect(DB::table('verifications')->orderBy('id')->get($columns)->all())->toEqual($before)
        ->and(DB::table('users')->orderBy('id')->get(['id', 'tier', 'legal_name', 'birth_date', 'status'])->all())->toEqual($users);
    assertIdImagesPurged($rejected);
    assertIdImagesPurged($revoked);
});

it('leaves an already purged row as it was', function () {
    $verification = Verification::factory()->for(User::factory()->tier2()->create())->create([
        'status' => VerificationStatus::Approved, 'reviewed_at' => now()->subDays(300), 'reviewed_by' => $this->reviewer->id,
        'id_image_path' => null, 'selfie_path' => null, 'images_purged_at' => now()->subDays(200),
    ]);

    purgeIdImages();

    expect($verification->fresh()->images_purged_at->equalTo(now()->subDays(200)))->toBeTrue();
});

it('purges an old decision of a user and keeps their newer pending resubmission', function () {
    $user = User::factory()->tier1()->create();
    $old = reviewedIdCheck(VerificationStatus::Rejected, now()->subDays(100), ['reject_reason' => 'blurry'], $user);
    $pending = reviewedIdCheck(VerificationStatus::Pending, null, ['created_at' => now()->subDays(1)], $user);

    purgeIdImages();

    assertIdImagesPurged($old);
    assertIdImagesKept($pending);
});

it('follows timers.id_image_purge_days', function () {
    W::setSetting('timers', 'id_image_purge_days', 30);
    $old = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(30));
    $kept = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(29));

    purgeIdImages();

    assertIdImagesPurged($old);
    assertIdImagesKept($kept);
});

it('refuses to run when the setting is :dataset, purging nothing', function (?int $days) {
    $timers = json_decode((string) DB::table('settings')->where('key', 'timers')->value('value'), true);
    unset($timers['id_image_purge_days']);

    if ($days !== null) {
        $timers['id_image_purge_days'] = $days;
    }

    DB::table('settings')->where('key', 'timers')->update(['value' => json_encode($timers)]);
    Settings::flush();
    $verification = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(1));

    expect(fn () => purgeIdImages())->toThrow(RuntimeException::class);

    assertIdImagesKept($verification);
})->with(['missing' => [null], 'zero' => [0], 'negative' => [-5]]);

it('purges more than one batch of 500', function () {
    $user = User::factory()->tier1()->create();
    $rows = [];

    foreach (range(1, 501) as $i) {
        $rows[] = [
            'user_id' => $user->id, 'id_type' => 'philsys', 'id_image_path' => "verifications/batch-{$i}/id.jpg", 'selfie_path' => "verifications/batch-{$i}/selfie.jpg",
            'status' => 'rejected', 'reject_reason' => 'blurry', 'reviewed_by' => $this->reviewer->id, 'reviewed_at' => now()->subDays(100),
            'created_at' => now()->subDays(101), 'updated_at' => now()->subDays(100),
        ];
        Storage::disk(VerificationService::DISK)->put("verifications/batch-{$i}/id.jpg", 'id');
        Storage::disk(VerificationService::DISK)->put("verifications/batch-{$i}/selfie.jpg", 'selfie');
    }

    DB::table('verifications')->insert($rows);

    purgeIdImages();

    expect(DB::table('verifications')->whereNull('images_purged_at')->count())->toBe(0)
        ->and(DB::table('verifications')->whereNotNull('id_image_path')->count())->toBe(0)
        ->and(Storage::disk(VerificationService::DISK)->allFiles())->toBe([]);
});

it('changes nothing when it runs a second time', function () {
    reviewedIdCheck(VerificationStatus::Approved, now()->subDays(100));
    reviewedIdCheck(VerificationStatus::Rejected, now()->subDays(5), ['reject_reason' => 'blurry']);
    reviewedIdCheck(VerificationStatus::Pending, null);
    purgeIdImages();
    $rows = DB::table('verifications')->orderBy('id')->get()->all();
    $files = Storage::disk(VerificationService::DISK)->allFiles();
    $this->travel(1)->minutes();

    purgeIdImages();

    expect(DB::table('verifications')->orderBy('id')->get()->all())->toEqual($rows)
        ->and(Storage::disk(VerificationService::DISK)->allFiles())->toBe($files)
        ->and($files)->toHaveCount(4);
});

it('leaves a row whose file could not be deleted untouched, purges the others and reports it once', function () {
    Exceptions::fake();
    $deletable = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(100));
    $stuck = reviewedIdCheck(VerificationStatus::Rejected, now()->subDays(100), ['reject_reason' => 'blurry']);
    $disk = Storage::disk(VerificationService::DISK);
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('delete')->andReturnUsing(function (string|array $paths) use ($disk, $stuck): bool {
        foreach ((array) $paths as $path) {
            if ($path === $stuck->selfie_path) {
                throw new RuntimeException('Object storage unavailable');
            }
        }

        return $disk->delete($paths);
    });
    Storage::set(VerificationService::DISK, $failing);

    purgeIdImages();

    assertIdImagesPurged($deletable);
    $row = $stuck->fresh();
    expect($row->id_image_path)->toBe($stuck->id_image_path)
        ->and($row->selfie_path)->toBe($stuck->selfie_path)
        ->and($row->images_purged_at)->toBeNull();
    $disk->assertExists($stuck->selfie_path);
    Exceptions::assertReportedCount(1);
});

it('retries a row left untouched on the next run', function () {
    $stuck = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(100));
    $disk = Storage::disk(VerificationService::DISK);
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('delete')->andReturn(false);
    Storage::set(VerificationService::DISK, $failing);
    Exceptions::fake();
    purgeIdImages();
    expect($stuck->fresh()->images_purged_at)->toBeNull();

    Storage::set(VerificationService::DISK, $disk);
    purgeIdImages();

    assertIdImagesPurged($stuck);
});

it('touches no other table and writes no admin log', function () {
    reviewedIdCheck(VerificationStatus::Approved, now()->subDays(100));
    $before = [DB::table('admin_logs')->count(), DB::table('users')->orderBy('id')->get()->all(), DB::table('ledger_entries')->count(), DB::table('notifications')->count()];

    purgeIdImages();

    expect([DB::table('admin_logs')->count(), DB::table('users')->orderBy('id')->get()->all(), DB::table('ledger_entries')->count(), DB::table('notifications')->count()])->toEqual($before);
});

// --- the console after a purge ----------------------------------------------------------

it('shows the review page with the images removed and answers 410 to the image routes, writing no image view', function () {
    $verification = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(100));
    $user = $verification->user;
    purgeIdImages();
    $staff = AF::staff('moderator');

    $page = AF::get($staff, "/admin/verifications/{$user->ulid}");
    $page->assertOk();
    $props = AF::props($page);
    expect($props['verification']['images_purged'])->toBeTrue()
        ->and($props['verification']['id_image_url'])->toBeNull()
        ->and($props['verification']['selfie_url'])->toBeNull()
        ->and($props['verification']['status'])->toBe('approved');
    $views = AF::sensitiveViews();

    $id = AF::get($staff, "/admin/verifications/{$user->ulid}/images/id")->assertStatus(410);
    $selfie = AF::get($staff, "/admin/verifications/{$user->ulid}/images/selfie")->assertStatus(410);
    expect($id->exception?->getMessage())->toBe('Image deleted.')
        ->and($selfie->exception?->getMessage())->toBe('Image deleted.');

    expect(AF::sensitiveViews())->toBe($views);
});

it('answers 410, not 500, for an image whose file is missing on disk and writes no image view', function (string $kind) {
    $verification = reviewedIdCheck(VerificationStatus::Approved, now()->subDays(10));
    Storage::disk(VerificationService::DISK)->delete($kind === 'id' ? $verification->id_image_path : $verification->selfie_path);

    $response = AF::get(AF::staff('admin'), "/admin/verifications/{$verification->user->ulid}/images/{$kind}")->assertStatus(410);

    expect($response->exception?->getMessage())->toBe('Image deleted.')
        ->and(AF::sensitiveViews())->toBe(0);
})->with(['id', 'selfie']);

// --- schedule ---------------------------------------------------------------------------

it('schedules PurgeIdImages daily at 03:00 Manila time, without overlapping, on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => $event->description === PurgeIdImages::class);

    expect($event)->not->toBeNull('PurgeIdImages is not scheduled');
    expect($event->nextRunDate()->setTimezone('Asia/Manila')->format('H:i'))->toBe('03:00')
        ->and($event->nextRunDate(now()->addDay())->diffInHours($event->nextRunDate(now()->addDays(2))))->toEqual(24.0)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and(is_subclass_of(PurgeIdImages::class, ShouldQueue::class))->toBeTrue();
});
