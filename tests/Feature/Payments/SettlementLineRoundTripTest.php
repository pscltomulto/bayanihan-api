<?php

use App\Payments\SettlementLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/*
| Phase 10 plan task 12 (carried 9b LOW): a SettlementLine survives the cache
| round trip to the microsecond. toArray() writes settled_at as an ISO 8601
| UTC string with microseconds (toIso8601ZuluString('microsecond'), e.g.
| 2026-11-20T01:15:30.123456Z); fromArray() parses it back in UTC, so the
| line read back is the same instant with offset +00:00.
*/

function settlementLineAt(CarbonImmutable $at): SettlementLine
{
    return new SettlementLine('chk_sweep_0001', 'cash_in', 50000, 1250, 48750, $at);
}

it('writes settled_at as UTC with microseconds', function () {
    $line = settlementLineAt(CarbonImmutable::parse('2026-11-20 09:15:30.123456', 'Asia/Manila'));

    expect($line->toArray()['settled_at'])->toBe('2026-11-20T01:15:30.123456Z');
});

it('reads back the same instant to the microsecond, in UTC', function () {
    $original = CarbonImmutable::parse('2026-11-20 09:15:30.123456', 'Asia/Manila');

    $back = SettlementLine::fromArray(settlementLineAt($original)->toArray())->settledAt;

    expect($back->equalTo($original))->toBeTrue()
        ->and($back->format('Y-m-d H:i:s.u'))->toBe('2026-11-20 01:15:30.123456')
        ->and($back->getOffsetString())->toBe('+00:00');
});

it('survives a cache store and read to the microsecond', function () {
    $original = CarbonImmutable::parse('2026-11-19T23:59:59.000001Z');
    Cache::put('settlement-line-round-trip', settlementLineAt($original)->toArray(), 60);

    $back = SettlementLine::fromArray(Cache::get('settlement-line-round-trip'));

    expect($back->settledAt->format('Y-m-d\TH:i:s.uP'))->toBe('2026-11-19T23:59:59.000001+00:00')
        ->and($back->toArray())->toBe(settlementLineAt($original)->toArray());
});
