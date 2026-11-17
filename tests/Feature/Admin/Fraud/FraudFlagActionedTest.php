<?php

use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\FraudService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Decision 0008 8b #10: a cash-out freeze or a suspension posted with
| `fraud_flag` (the flag's ulid) marks that flag `actioned` with reviewed_by
| and reviewed_at in the same transaction, when the flag is open and names
| the user; the single log's `after` then carries `fraud_flag`. Otherwise the
| flag is left alone and the action still runs. Staff linked to either user
| of the flag are refused (403 ADMIN_SELF_ACTION) and nothing is written.
*/

beforeEach(function () {
    R::boot();
    // The freeze needs a recent password confirmation since 9b (decision 0009 Q10).
    AF::confirmPassword();
    $this->admin = AF::staff('admin');
    $this->ana = T::poster(500);
    $this->ben = T::poster(500);
    $this->flag = actionedFlagRow($this->ana, $this->ben);
});

function actionedFlagRow(User $a, User $b, string $status = 'open', ?int $reviewedBy = null): object
{
    $id = DB::table('fraud_flags')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()),
        'kind' => 'pair_trading',
        'user_id' => $a->id,
        'other_user_id' => $b->id,
        'details' => json_encode(['task_ulids' => [], 'count' => 3]),
        'status' => $status,
        'reviewed_by' => $reviewedBy,
        'reviewed_at' => $reviewedBy === null ? null : now()->subDay(),
        'dedupe_key' => "pair_trading:{$a->id}:{$b->id}",
        'created_at' => now()->subDays(2),
        'updated_at' => now()->subDays(2),
    ]);

    return DB::table('fraud_flags')->where('id', $id)->first();
}

function actionedPost(AdminUser $staff, User $user, string $action, ?string $flagUlid): TestResponse
{
    $body = ['reason' => 'Pair trading confirmed'] + ($flagUlid === null ? [] : ['fraud_flag' => $flagUlid]);

    return AF::post($staff, "/admin/users/{$user->ulid}/{$action}", $body, '/admin/fraud-flags');
}

function actionedFlag(object $flag): object
{
    return DB::table('fraud_flags')->where('id', $flag->id)->first();
}

function actionedState(): array
{
    return AF::stateWith('fraud_flags', 'ledger_entries') + ['frozen' => DB::table('wallets')->orderBy('user_id')->pluck('cash_out_frozen', 'user_id')->all()];
}

dataset('flag actions', [
    'freeze' => ['cash-out-freeze', 'cash_out_freeze'],
    'suspend' => ['suspend', 'user_suspend'],
]);

it('marks the flag actioned with the reviewer when the action is taken from it (:dataset)', function (string $path, string $logAction, string $role, string $who) {
    $staff = AF::staff($role);
    $user = $this->{$who};

    AF::assertFlashSuccess(actionedPost($staff, $user, $path, $this->flag->ulid));

    $flag = actionedFlag($this->flag);
    expect($flag->status)->toBe('actioned')
        ->and((int) $flag->reviewed_by)->toBe($staff->id)
        ->and($flag->reviewed_at)->not->toBeNull();
    $log = AF::assertLogged($staff, $logAction, $user, null, ['fraud_flag' => $this->flag->ulid]);
    expect(AF::writes())->toBe(1)
        ->and(AF::logs('fraud_clear'))->toHaveCount(0);

    if ($path === 'cash-out-freeze') {
        expect(WF::wallet($user)->cash_out_frozen)->toBeTrue()
            ->and($log->after)->toMatchArray(['cash_out_frozen' => true]);
    } else {
        expect(DB::table('users')->where('id', $user->id)->value('status'))->toBe('suspended')
            ->and($log->after)->toMatchArray(['status' => 'suspended']);
    }
})->with('flag actions')->with(['owner', 'admin'])->with(['ana', 'ben']);

it('leaves a flag that does not name the user alone and still acts (:dataset)', function (string $path, string $logAction) {
    $cara = T::poster(500);

    AF::assertFlashSuccess(actionedPost($this->admin, $cara, $path, $this->flag->ulid));

    expect((array) actionedFlag($this->flag))->toBe((array) $this->flag);
    $log = AF::assertLogged($this->admin, $logAction, $cara);
    expect($log->after)->not->toHaveKey('fraud_flag');
})->with('flag actions');

it('leaves a flag that is no longer open alone and still acts (:dataset)', function (string $path, string $logAction, string $status) {
    $owner = AF::staff('owner');
    $flag = actionedFlagRow(T::poster(0), $this->ana, $status, $owner->id);

    AF::assertFlashSuccess(actionedPost($this->admin, $this->ana, $path, $flag->ulid));

    $after = actionedFlag($flag);
    expect((array) $after)->toBe((array) $flag)
        ->and((int) $after->reviewed_by)->toBe($owner->id);
    $log = AF::assertLogged($this->admin, $logAction, $this->ana);
    expect($log->after)->not->toHaveKey('fraud_flag');
})->with('flag actions')->with(['cleared', 'actioned']);

it('acts without touching any flag when the ulid matches none (:dataset)', function (string $path, string $logAction) {
    $flags = DB::table('fraud_flags')->orderBy('id')->get()->map(fn (object $r) => (array) $r)->all();

    AF::assertFlashSuccess(actionedPost($this->admin, $this->ana, $path, strtolower((string) Str::ulid())));

    expect(DB::table('fraud_flags')->orderBy('id')->get()->map(fn (object $r) => (array) $r)->all())->toBe($flags);
    $log = AF::assertLogged($this->admin, $logAction, $this->ana);
    expect($log->after)->not->toHaveKey('fraud_flag');
})->with('flag actions');

it('refuses staff linked to either user of the flag and writes nothing (:dataset)', function (string $path, string $logAction, string $linked) {
    $before = actionedState();

    AF::assertSelfRefused(actionedPost(AF::staff('owner', linked: $this->{$linked}), $this->ana, $path, $this->flag->ulid));

    expect(actionedState())->toBe($before);
})->with('flag actions')->with(['ana', 'ben']);

it('rolls back the action and the flag when the log write fails (:dataset)', function (string $path, string $logAction) {
    $before = actionedState();
    AF::failAfterLog();

    actionedPost($this->admin, $this->ana, $path, $this->flag->ulid)->assertStatus(500);

    expect(actionedState())->toBe($before)
        ->and(actionedFlag($this->flag)->status)->toBe('open');
})->with('flag actions');

it('leaves the flag open when the staff member may not manage fraud flags', function () {
    $moderator = AF::staff('moderator');
    $fraud = app(FraudService::class);

    $result = DB::transaction(fn () => $fraud->actionFlag($moderator, $this->ana, $this->flag->ulid));

    expect($result)->toBeNull()
        ->and(actionedFlag($this->flag))->status->toBe('open')->reviewed_by->toBeNull()->reviewed_at->toBeNull();

    expect(DB::transaction(fn () => $fraud->actionFlag($this->admin, $this->ana, $this->flag->ulid)))->not->toBeNull()
        ->and(actionedFlag($this->flag))->status->toBe('actioned')->reviewed_by->toBe($this->admin->id);
});
