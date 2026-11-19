<?php

use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskRace;

/*
| Phase 10 plan task 2: PurgeIdImages racing a staff member opening an ID
| image. The purge runs in its own process (tests/Support/purge-op.php) on
| the same fake disk while this process loads the image again and again; every
| load answers the image (200) or "image removed" (410), never a 500, and the
| load after the purge answers 410.
*/

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake(VerificationService::DISK);
});

it('answers every image load during a purge with the image or 410, never 500', function () {
    $staff = AF::staff('admin');
    $reviewer = AF::staff('admin');
    $other = User::factory()->tier1()->create();
    $disk = Storage::disk(VerificationService::DISK);
    $rows = [];

    foreach (range(1, 400) as $i) {
        $rows[] = [
            'user_id' => $other->id, 'id_type' => 'philsys', 'id_image_path' => "verifications/race-{$i}/id.jpg", 'selfie_path' => "verifications/race-{$i}/selfie.jpg",
            'status' => 'rejected', 'reject_reason' => 'blurry', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()->subDays(100),
            'created_at' => now()->subDays(101), 'updated_at' => now()->subDays(100),
        ];
        $disk->put("verifications/race-{$i}/id.jpg", 'id');
        $disk->put("verifications/race-{$i}/selfie.jpg", 'selfie');
    }

    DB::table('verifications')->insert($rows);
    $user = User::factory()->tier2()->create();
    $target = Verification::factory()->for($user)->create(['status' => 'approved', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()->subDays(100), 'created_at' => now()->subDays(101)]);
    $disk->put($target->id_image_path, 'id-bytes');
    $disk->put($target->selfie_path, 'selfie-bytes');
    $url = "/admin/verifications/{$user->ulid}/images/id";
    AF::get($staff, $url)->assertOk();

    $input = new InputStream;
    $process = new Process([PHP_BINARY, base_path('tests/Support/purge-op.php'), $disk->path('')], base_path(), TaskRace::env(), null, 120);
    $process->setInput($input);
    $process->start();
    $process->waitUntil(fn () => str_contains($process->getOutput(), 'READY'));
    $input->write("GO\n");
    $input->close();

    $statuses = [];

    while ($process->isRunning() && count($statuses) < 25) {
        Cache::flush();
        $statuses[] = AF::get(null, $url)->getStatusCode();
    }

    $process->wait();
    Cache::flush();
    $after = AF::get(null, $url)->getStatusCode();

    expect($process->getExitCode())->toBe(0, 'purge-op failed: '.$process->getOutput().$process->getErrorOutput())
        ->and(array_values(array_diff($statuses, [200, 410])))->toBe([], 'statuses during the purge: '.implode(',', $statuses))
        ->and($after)->toBe(410)
        ->and($target->fresh()->images_purged_at)->not->toBeNull();
});
