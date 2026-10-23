<?php

use App\Enums\AdminAction;
use App\Enums\Language;
use App\Enums\ModerationLanguage;
use App\Enums\PaymentProvider;
use App\Models\AdminLog;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\LedgerEntry;
use App\Models\ModerationWord;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

// Owner decisions of 2026-10-23 (docs/decisions/0001-phase-1-schema.md #10-#12).

// ---------------------------------------------------------------------------
// #10 Cebuano moderation list
// ---------------------------------------------------------------------------

it('offers en, fil and ceb as moderation languages, while the app language stays en and fil', function () {
    expect(array_map(fn ($case) => $case->value, ModerationLanguage::cases()))->toBe(['en', 'fil', 'ceb'])
        ->and(array_map(fn ($case) => $case->value, Language::cases()))->toEqualCanonicalizing(['en', 'fil']);
});

it('stores a Cebuano moderation word', function () {
    $word = ModerationWord::factory()->create(['language' => ModerationLanguage::Ceb]);

    expect(DB::table('moderation_words')->where('id', $word->id)->value('language'))->toBe('ceb');
});

// ---------------------------------------------------------------------------
// #11 Nullable admin_logs.subject_id and morph aliases
// ---------------------------------------------------------------------------

it('saves a setting_change log with a null subject_id and the key in before/after', function () {
    $log = AdminLog::factory()->create([
        'action' => AdminAction::SettingChange,
        'subject_type' => 'setting',
        'subject_id' => null,
        'before' => ['key' => 'fees', 'value' => ['rate_percent' => 5]],
        'after' => ['key' => 'fees', 'value' => ['rate_percent' => 6]],
    ]);

    $row = DB::table('admin_logs')->where('id', $log->id)->first();

    expect($row->subject_type)->toBe('setting')
        ->and($row->subject_id)->toBeNull()
        ->and(json_decode($row->after, true)['key'])->toBe('fees');
});

it('associates an admin log with a wallet through its morph alias', function () {
    $user = User::factory()->create();
    $wallet = Wallet::query()->findOrFail($user->id);

    $log = AdminLog::factory()->make();
    $log->subject()->associate($wallet);
    $log->save();

    $reloaded = AdminLog::query()->findOrFail($log->id);

    expect($reloaded->subject_type)->toBe('wallet')
        ->and($reloaded->subject_id)->toBe($user->id)
        ->and($reloaded->subject)->toBeInstanceOf(Wallet::class)
        ->and($reloaded->subject?->is($wallet))->toBeTrue();
});

it('has the morph alias :alias', function (string $alias, string $class) {
    expect(Relation::getMorphedModel($alias))->toBe($class)
        ->and((new $class)->getMorphClass())->toBe($alias);
})->with([
    ['setting', Setting::class],
    ['wallet', Wallet::class],
    ['ledger_entry', LedgerEntry::class],
    ['category', Category::class],
    ['barangay', Barangay::class],
    ['moderation_word', ModerationWord::class],
]);

// ---------------------------------------------------------------------------
// #12 Fake payment provider, blocked in production
// ---------------------------------------------------------------------------

it('has a fake payment provider', function () {
    expect(PaymentProvider::from('fake'))->toBe(PaymentProvider::Fake);
});

it('refuses the fake provider in the :environment environment', function (string $environment) {
    expect(fn () => PaymentProvider::Fake->assertUsable($environment))->toThrow(LogicException::class);
})->with(['production', 'prod', 'live', 'Production', 'staging2', '']);

it('refuses the fake provider when the app runs in production', function () {
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => PaymentProvider::Fake->assertUsable())->toThrow(LogicException::class);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('allows the fake provider outside production and real providers everywhere', function (PaymentProvider $provider, string $environment) {
    $provider->assertUsable($environment);

    expect(true)->toBeTrue();
})->with([
    [PaymentProvider::Fake, 'local'],
    [PaymentProvider::Fake, 'testing'],
    [PaymentProvider::Fake, 'staging'],
    [PaymentProvider::Paymongo, 'production'],
    [PaymentProvider::Xendit, 'production'],
]);
