<?php

use App\Jobs\PurgeIdImages;
use App\Models\User;
use App\Services\VerificationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;

/*
| Phase 10 plan task 2: the PurgeIdImages read finds its rows through an
| index, not a full scan of verifications. SQL is captured from the real job
| and EXPLAINed with its bindings.
*/

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake(VerificationService::DISK);
});

/**
 * @return list<array{sql: string, bindings: array<int, mixed>}>
 */
function hardeningPlanCapture(string $table, Closure $act, array $needles = []): array
{
    $captured = [];
    DB::listen(function (QueryExecuted $executed) use (&$captured, $table, $needles) {
        $sql = strtolower($executed->sql);

        if (! str_contains($sql, "`{$table}`")) {
            return;
        }

        foreach ($needles as $needle) {
            if (! str_contains($sql, strtolower($needle))) {
                return;
            }
        }

        $captured[] = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
    });

    $act();

    return $captured;
}

it('selects the ID images due for purging through an index on verifications', function () {
    $reviewer = AF::staff('admin');
    $users = collect(range(1, 20))->map(fn () => User::factory()->tier1()->create()->id)->all();
    $rows = [];

    foreach (range(1, 1500) as $i) {
        $kind = $i % 20;
        $purged = $kind < 12;
        $pending = $kind === 19;
        $reviewedAt = $pending ? null : now()->subDays($kind === 18 ? 120 : ($purged ? 200 + $i % 100 : $i % 80))->format('Y-m-d H:i:s');
        $rows[] = [
            'user_id' => $users[$i % 20], 'id_type' => 'philsys',
            'id_image_path' => $purged ? null : "verifications/plan-{$i}/id.jpg", 'selfie_path' => $purged ? null : "verifications/plan-{$i}/selfie.jpg",
            'status' => $pending ? 'pending' : ($i % 3 === 0 ? 'rejected' : 'approved'), 'reject_reason' => $i % 3 === 0 && ! $pending ? 'blurry' : null,
            'reviewed_by' => $pending ? null : $reviewer->id, 'reviewed_at' => $reviewedAt,
            'images_purged_at' => $purged ? now()->subDays(100)->format('Y-m-d H:i:s') : null,
            'created_at' => now()->subDays(250)->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s'),
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('verifications')->insert($chunk);
    }

    DB::statement('ANALYZE TABLE verifications');

    $queries = hardeningPlanCapture('verifications', fn () => app()->call([new PurgeIdImages, 'handle']), ['select', 'images_purged_at']);

    expect($queries)->not->toBeEmpty();

    foreach ($queries as $query) {
        $plan = array_values(array_filter(DB::select('EXPLAIN '.$query['sql'], $query['bindings']), fn (object $row) => $row->table === 'verifications'));
        expect($plan)->toHaveCount(1, 'EXPLAIN '.$query['sql'])
            ->and($plan[0]->type)->not->toBe('ALL', $query['sql'])
            ->and($plan[0]->key)->not->toBeNull($query['sql']);
    }
});
