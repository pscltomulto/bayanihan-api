<?php

use App\Services\Admin\StaffService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) F3: a staff write locks admin_users rows by primary key
| only (the actor, the target and, for a role change or deactivation, the
| owners), never through a scan that would X-lock every staff row.
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    AF::staff('owner');
    foreach (range(1, 40) as $i) {
        AF::staff($i % 2 === 0 ? 'admin' : 'moderator', twoFactor: false);
    }
    $this->member = AF::staff('admin');
    DB::statement('ANALYZE TABLE admin_users');
});

it('locks admin_users through the primary key on a staff write (:dataset)', function (string $write) {
    $locks = [];
    DB::listen(function (QueryExecuted $executed) use (&$locks) {
        $sql = strtolower($executed->sql);

        if (str_contains($sql, 'from `admin_users`') && str_contains($sql, 'for update')) {
            $locks[] = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    $service = app(StaffService::class);
    match ($write) {
        'deactivate' => $service->deactivate($this->owner, $this->member, 'Left'),
        'reset 2FA' => $service->resetTwoFactor($this->owner, $this->member, 'Lost phone'),
    };

    expect($locks)->toHaveCount(1)
        ->and(strtolower($locks[0]['sql']))->not->toContain('`role`');
    $plan = DB::select('EXPLAIN '.preg_replace('/\s+for update\s*$/i', '', $locks[0]['sql']), $locks[0]['bindings']);
    expect($plan)->toHaveCount(1)
        ->and($plan[0]->key)->toBe('PRIMARY')
        ->and($plan[0]->type)->toBeIn(['const', 'range']);
})->with(['deactivate', 'reset 2FA']);
