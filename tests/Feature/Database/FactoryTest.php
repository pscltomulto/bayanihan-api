<?php

use Illuminate\Support\Facades\DB;

dataset('models with factories', [
    'User', 'UserStats', 'UserCategoryStat', 'Device', 'OtpCode', 'PayoutAccount', 'Verification', 'Wallet',
    'LedgerEntry', 'CashIn', 'CashOut', 'PaymentWebhook', 'Category', 'Barangay', 'Setting', 'ModerationWord',
    'Task', 'TaskLocation', 'TaskPhoto', 'TaskReleasedWorker', 'Application', 'ApplicationPhoto',
    'ApplicationMessage', 'ChatMessage', 'ChatRead', 'Rating', 'Dispute', 'DisputeEvidence', 'Report',
    'AdminUser', 'AdminLog',
]);

it('creates and persists a valid :model through its factory', function (string $model) {
    $class = "App\\Models\\$model";

    $record = $class::factory()->create();

    expect($record->exists)->toBeTrue()
        ->and(DB::table($record->getTable())->count())->toBeGreaterThanOrEqual(1);
})->with('models with factories');

it('creates two :model rows without unique key collisions', function (string $model) {
    $class = "App\\Models\\$model";

    $class::factory()->count(2)->create();

    expect($class::query()->count())->toBeGreaterThanOrEqual(2);
})->with('models with factories');
