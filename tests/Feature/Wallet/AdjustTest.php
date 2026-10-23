<?php

use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\AdminUser;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\WalletService;
use Tests\Support\WalletFixtures as W;

/*
| adjust(User, int $amount, AdminUser, string $reason, string $key):
| user available +-amount against platform available -+amount (owner default:
| fails when the platform cannot cover a credit).
*/

beforeEach(fn () => W::boot());

/**
 * A user with 500 points and a platform wallet holding 100 (from a -100 adjustment).
 *
 * @return array{0: User, 1: User}
 */
function adjustWorld(): array
{
    $user = W::user();
    W::fund($user, 500);
    W::service()->adjust($user, -100, W::admin(), 'Seed platform', 'adjust:seed');

    return [$user, W::platform()];
}

it('debits the user and credits the platform on a negative adjustment', function () {
    $user = W::user();
    W::fund($user, 500);
    $platform = W::platform();

    $group = W::service()->adjust($user, -100, W::admin(), 'Duplicate cash-in', 'adjust:1');

    expect(W::legs($group))->toBe([
        ['adjustment', $user->id, 'available', -100, 400],
        ['adjustment', $platform->id, 'available', 100, 100],
    ])
        ->and(W::groupSum($group))->toBe(0);
});

it('credits the user out of the platform wallet on a positive adjustment', function () {
    [$user, $platform] = adjustWorld();

    $group = W::service()->adjust($user, 40, W::admin(), 'Goodwill', 'adjust:2');

    expect(W::legs($group))->toBe([
        ['adjustment', $user->id, 'available', 40, 440],
        ['adjustment', $platform->id, 'available', -40, 60],
    ])
        ->and(W::groupSum($group))->toBe(0);
});

it('stores the admin and the reason on every adjustment row', function () {
    $user = W::user();
    W::fund($user, 500);
    $admin = W::admin();

    $group = W::service()->adjust($user, -100, $admin, 'Duplicate cash-in', 'adjust:1');
    $rows = LedgerEntry::query()->where('group_ulid', $group->groupUlid)->get();

    expect($rows->pluck('admin_user_id')->unique()->all())->toBe([$admin->id])
        ->and($rows->pluck('reason')->unique()->all())->toBe(['Duplicate cash-in'])
        ->and(W::keys($group))->toBe(['adjust:adjust:1:1', 'adjust:adjust:1:2']);
});

it('bumps user and platform versions exactly once each', function () {
    $user = W::user();
    W::fund($user, 500);
    $platform = W::platform();
    $before = W::snapshot();

    W::service()->adjust($user, -100, W::admin(), 'Correction', 'adjust:1');
    $after = W::snapshot();

    expect($after[$user->id]['version'])->toBe($before[$user->id]['version'] + 1)
        ->and($after[$platform->id]['version'])->toBe($before[$platform->id]['version'] + 1);
});

it('throws InsufficientPoints and writes nothing when a debit exceeds the user available', function () {
    $user = W::user();
    W::fund($user, 50);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -51, W::admin(), 'Correction', 'adjust:1'))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});

it('throws InsufficientPoints and writes nothing when the platform cannot cover a credit', function () {
    [$user] = adjustWorld();
    $before = W::state();

    expect(fn () => W::service()->adjust($user, 101, W::admin(), 'Goodwill', 'adjust:2'))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation and writes nothing for a zero amount', function () {
    $user = W::user();
    W::fund($user, 500);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, 0, W::admin(), 'Nothing', 'adjust:1'))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation and writes nothing for an empty reason', function (string $reason) {
    $user = W::user();
    W::fund($user, 500);
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -10, W::admin(), $reason, 'adjust:1'))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with(['empty' => '', 'blank' => '   ']);

it('throws InvalidWalletOperation and writes nothing for an amount beyond the limit', function (int $amount) {
    [$user] = adjustWorld();
    $before = W::state();

    expect(fn () => W::service()->adjust($user, $amount, W::admin(), 'Correction', 'adjust:big'))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with([WalletService::MAX_ADJUSTMENT + 1, -WalletService::MAX_ADJUSTMENT - 1, PHP_INT_MIN]);

it('accepts an amount at the limit (and fails only on the balance)', function () {
    [$user] = adjustWorld();

    expect(fn () => W::service()->adjust($user, -WalletService::MAX_ADJUSTMENT, W::admin(), 'Correction', 'adjust:max'))->toThrow(InsufficientPoints::class);
});

it('throws InvalidWalletOperation for a reason over 255 characters', function () {
    [$user] = adjustWorld();

    expect(fn () => W::service()->adjust($user, -10, W::admin(), str_repeat('r', 256), 'adjust:1'))->toThrow(InvalidWalletOperation::class);
    expect(W::service()->adjust($user, -10, W::admin(), str_repeat('r', 255), 'adjust:2')->replayed)->toBeFalse();
});

it('throws InvalidWalletOperation when the target is the platform user', function () {
    adjustWorld();
    $before = W::state();

    expect(fn () => W::service()->adjust(W::platform(), -10, W::admin(), 'Correction', 'adjust:1'))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation when the admin does not exist', function () {
    [$user] = adjustWorld();
    $deleted = W::admin();
    $deleted->forceFill(['id' => $deleted->id + 1000])->exists = true;
    $before = W::state();

    expect(fn () => W::service()->adjust($user, -10, AdminUser::factory()->make(), 'Correction', 'adjust:1'))->toThrow(InvalidWalletOperation::class)
        ->and(fn () => W::service()->adjust($user, -10, $deleted, 'Correction', 'adjust:2'))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
});
