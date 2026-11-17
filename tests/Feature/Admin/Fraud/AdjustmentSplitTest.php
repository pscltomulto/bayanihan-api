<?php

use App\Jobs\DetectFraud;
use App\Models\AdjustmentRequest;
use App\Models\User;
use App\Services\Admin\AdjustmentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 13, owner decision Q14 (decision 0009): a detection-only
| adjustment_split flag. The per-requester limit (owner decision O3) can't see
| a split across staff, so DetectFraud flags a user whose adjustments executed
| without a second approval, by two or more different staff members, sum in
| absolute value over limits.adjustment_approval_over (1000) within 24 hours.
|
| Contract assumed: FraudFlagKind::AdjustmentSplit ('adjustment_split'); one
| open flag, user_id = the adjusted user, other_user_id null, details naming
| the staff ids and the total; a dedupe_key so a rerun adds none. Approved
| adjustments (admin_logs.approved_by set) don't count. Nothing else changes:
| no money moves, no admin log.
*/

beforeEach(function () {
    R::boot();
    $this->ana = AF::staff('admin');
    $this->ben = AF::staff('admin');
    $this->owner = AF::staff('owner');
    $this->user = T::poster(5000);
});

function splitAdjust(object $staff, User $user, int $amount): ?AdjustmentRequest
{
    return app(AdjustmentService::class)->request($staff, $user, $amount, 'Duplicate GCash cash-in', 'split-'.bin2hex(random_bytes(6)));
}

function splitFlags(): array
{
    return DB::table('fraud_flags')->where('kind', 'adjustment_split')->orderBy('id')->get()->all();
}

function splitRun(): void
{
    app()->call([new DetectFraud, 'handle']);
}

it('flags two staff members each adjusting ₱800 on one user within 24 hours without approval', function () {
    expect(splitAdjust($this->ana, $this->user, -800))->toBeNull()
        ->and(splitAdjust($this->ben, $this->user, -800))->toBeNull();
    $before = AF::stateWith('ledger_entries');

    splitRun();

    $flags = splitFlags();
    expect($flags)->toHaveCount(1)
        ->and((int) $flags[0]->user_id)->toBe($this->user->id)
        ->and($flags[0]->other_user_id)->toBeNull()
        ->and($flags[0]->status)->toBe('open')
        ->and(AF::stateWith('ledger_entries'))->toBe($before);
});

it('adds no second adjustment_split flag on a rerun', function () {
    splitAdjust($this->ana, $this->user, -800);
    splitAdjust($this->ben, $this->user, -800);

    splitRun();
    splitRun();

    expect(splitFlags())->toHaveCount(1);
});

it('does not count an adjustment that had a second approval', function () {
    expect(splitAdjust($this->ana, $this->user, -800))->toBeNull();
    $pending = splitAdjust($this->ben, $this->user, -1500);
    expect($pending)->not->toBeNull();
    app(AdjustmentService::class)->approve($this->owner, $pending);

    splitRun();

    expect(splitFlags())->toBe([]);
});

it('does not flag one staff member\'s adjustments, which the request limit already counts', function () {
    splitAdjust($this->ana, $this->user, -500);
    splitAdjust($this->ana, $this->user, -400);

    splitRun();

    expect(splitFlags())->toBe([]);
});

it('does not flag adjustments more than 24 hours apart', function () {
    splitAdjust($this->ana, $this->user, -800);
    $this->travel(25)->hours();
    splitAdjust($this->ben, $this->user, -800);

    splitRun();

    expect(splitFlags())->toBe([]);
});

it('does not flag a total at the limit', function () {
    splitAdjust($this->ana, $this->user, -500);
    splitAdjust($this->ben, $this->user, -500);

    splitRun();

    expect(splitFlags())->toBe([]);
});

it('reads the limit from limits.adjustment_approval_over', function () {
    W::setSetting('limits', 'adjustment_approval_over', 2000);
    splitAdjust($this->ana, $this->user, -800);
    splitAdjust($this->ben, $this->user, -800);

    splitRun();

    expect(splitFlags())->toBe([]);
});
