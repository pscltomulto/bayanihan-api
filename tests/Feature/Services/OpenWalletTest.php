<?php

use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletService;

it('opens a zero wallet for a user without one', function () {
    $user = User::factory()->withoutWalletAndStats()->create();

    $wallet = app(WalletService::class)->openWallet($user);

    expect($wallet)->toBeInstanceOf(Wallet::class)
        ->and($wallet->user_id)->toBe($user->id)
        ->and($wallet->exists)->toBeTrue();

    $stored = Wallet::query()->findOrFail($user->id);
    expect([$stored->available, $stored->locked, $stored->pending_cash_out, $stored->lifetime_earned, $stored->lifetime_cash_in])
        ->each->toBe(0)
        ->and($stored->cash_out_frozen)->toBeFalse();
});

it('writes no ledger rows when opening a wallet', function () {
    $user = User::factory()->withoutWalletAndStats()->create();

    app(WalletService::class)->openWallet($user);

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('returns the existing wallet instead of opening a second one', function () {
    $user = User::factory()->withoutWalletAndStats()->create();
    $first = app(WalletService::class)->openWallet($user);

    $second = app(WalletService::class)->openWallet($user);

    expect($second->user_id)->toBe($first->user_id)
        ->and(Wallet::query()->where('user_id', $user->id)->count())->toBe(1);
});
