<?php

use App\Models\Dispute;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7 and Q10: POST /disputes/{ulid}/evidence adds photos until the
| dispute is resolved, at most limits.max_dispute_photos (4) per side,
| re-encoded on the private proofs disk and served to the two parties only by
| 30-minute signed links (GET /disputes/{ulid}/evidence/{ulid}, no token).
*/

beforeEach(fn () => R::boot('disputes.show', 'disputes.statement', 'disputes.evidence.store', 'disputes.evidence.show'));

/**
 * @return array{poster: User, worker: User, task: Task, dispute: Dispute}
 */
function evidenceWorld(int $posterPhotos = 0): array
{
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker);
    $dispute = R::disputeRow($task);
    R::evidenceRows($dispute, $poster, $posterPhotos);

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task->fresh(), 'dispute' => $dispute];
}

it('adds the poster\'s photos to the dispute: 200 with the dispute keys and the new evidence', function () {
    $w = evidenceWorld(1);

    $response = R::evidence($w['poster'], $w['dispute'], W::photos(2));

    $response->assertOk();
    expect(array_keys($response->json('data')))->toEqualCanonicalizing(R::DISPUTE_KEYS)
        ->and($response->json('data.evidence.poster'))->toHaveCount(3)
        ->and($response->json('data.evidence.worker'))->toBe([])
        ->and(DB::table('dispute_evidence')->where('user_id', $w['poster']->id)->count())->toBe(3);
});

it('refuses a fifth poster photo with 422 on photos and deletes the new file', function () {
    $w = evidenceWorld(4);
    $files = Storage::disk('proofs')->allFiles();

    AuthFixtures::assertValidationError(R::evidence($w['poster'], $w['dispute'], W::photos(1)), 'photos');

    expect(DB::table('dispute_evidence')->count())->toBe(4)
        ->and(Storage::disk('proofs')->allFiles())->toBe($files);
});

it('refuses 3 more when 2 are stored, storing none of them', function () {
    $w = evidenceWorld(2);

    AuthFixtures::assertValidationError(R::evidence($w['poster'], $w['dispute'], W::photos(3)), 'photos');

    expect(DB::table('dispute_evidence')->count())->toBe(2)
        ->and(Storage::disk('proofs')->allFiles())->toHaveCount(2);
});

it('counts the worker\'s 4 photos apart from the poster\'s 4', function () {
    $w = evidenceWorld(4);

    R::evidence($w['worker'], $w['dispute'], W::photos(4))->assertOk();

    expect(DB::table('dispute_evidence')->where('user_id', $w['worker']->id)->count())->toBe(4);
    AuthFixtures::assertValidationError(R::evidence($w['worker'], $w['dispute'], W::photos(1)), 'photos');
});

it('counts photos sent with the statement in the worker\'s 4', function () {
    $w = evidenceWorld();
    R::statement($w['worker'], $w['dispute'], ['statement' => 'Nilinis ko po lahat, may mga litrato.', 'photos' => W::photos(3)])->assertOk();

    AuthFixtures::assertValidationError(R::evidence($w['worker'], $w['dispute'], W::photos(2)), 'photos');
    R::evidence($w['worker'], $w['dispute'], W::photos(1))->assertOk();
    expect(DB::table('dispute_evidence')->where('user_id', $w['worker']->id)->count())->toBe(4);
});

it('follows limits.max_dispute_photos', function () {
    A::setLimit('max_dispute_photos', 2);
    $w = evidenceWorld(2);

    AuthFixtures::assertValidationError(R::evidence($w['poster'], $w['dispute'], W::photos(1)), 'photos');
});

it('refuses evidence with no photo with 422 on photos', function () {
    $w = evidenceWorld();

    AuthFixtures::assertValidationError(R::evidence($w['poster'], $w['dispute'], []), 'photos');
});

it('refuses evidence on a resolved dispute with 409 DISPUTE_RESOLVED and keeps no file', function () {
    [$poster, $worker] = R::pair();
    $dispute = R::resolvedDispute(R::completed($poster, $worker));

    assertErrorShape(R::evidence($poster, $dispute, W::photos(1)), 409, 'DISPUTE_RESOLVED');
    expect(Storage::disk('proofs')->allFiles())->toBe([])
        ->and(DB::table('dispute_evidence')->count())->toBe(0);
});

it('accepts evidence after the response time passed while the dispute is open', function () {
    $w = evidenceWorld();
    $this->travel(30)->hours();

    R::evidence($w['worker'], $w['dispute'], W::photos(1))->assertOk();
});

it('stores evidence re-encoded without EXIF GPS on the proofs disk only', function () {
    $w = evidenceWorld();

    R::evidence($w['poster'], $w['dispute'], [ImageFixtures::jpegWithGps()])->assertOk();

    $path = (string) DB::table('dispute_evidence')->value('path');
    $exif = @exif_read_data(Storage::disk('proofs')->path($path));
    expect(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude')
        ->and($path)->toStartWith("proofs/disputes/{$w['task']->ulid}/")
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('chat')->allFiles())->toBe([])
        ->and(Storage::disk('applications')->allFiles())->toBe([]);
});

it('serves an evidence photo by its signed url without a token, as a JPEG', function () {
    $w = evidenceWorld(1);
    $url = R::showDispute($w['worker'], $w['dispute'])->assertOk()->json('data.evidence.poster.0.url');

    expect($url)->toContain('signature=')->toContain('expires=');
    $photo = A::guest()->get($url);

    $photo->assertOk();
    expect($photo->headers->get('Content-Type'))->toBe('image/jpeg');
});

it('signs the evidence url for 30 minutes and refuses it after 31', function () {
    $w = evidenceWorld(1);
    $url = R::showDispute($w['poster'], $w['dispute'])->assertOk()->json('data.evidence.poster.0.url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBeGreaterThan(time() + 29 * 60)->toBeLessThanOrEqual(time() + 30 * 60 + 5);

    $this->travel(31)->minutes();
    A::guest()->get($url)->assertForbidden();
});

it('refuses an unsigned or tampered evidence url with 403 (:dataset)', function (Closure $tamper) {
    $w = evidenceWorld(1);
    $url = R::showDispute($w['poster'], $w['dispute'])->assertOk()->json('data.evidence.poster.0.url');

    A::guest()->get($tamper($url))->assertForbidden();
})->with([
    'no signature' => [fn (string $url) => explode('?', $url)[0]],
    'flipped signature' => [fn (string $url) => preg_replace('/signature=(.)/', 'signature=$1'.'0', $url)],
    'later expiry' => [fn (string $url) => preg_replace('/expires=\d+/', 'expires='.(time() + 86400), $url)],
]);

it('answers 404 for evidence of another dispute signed under this dispute', function () {
    $w = evidenceWorld(1);
    $other = evidenceWorld(1);
    $foreign = DB::table('dispute_evidence')->where('dispute_id', $other['dispute']->id)->value('ulid');

    A::guest()->get(URL::temporarySignedRoute('api.v1.disputes.evidence.show', now()->addMinutes(30), ['dispute' => $w['dispute']->ulid, 'evidence' => $foreign]))->assertNotFound();
});

it('constrains both route keys to ulids and serves the photo route without authentication, throttled by dispute-photos', function () {
    $route = app('router')->getRoutes()->getByName('api.v1.disputes.evidence.show');

    expect($route)->not->toBeNull()
        ->and($route->wheres)->toHaveKeys(['dispute', 'evidence'])
        ->and($route->gatherMiddleware())->toContain('signed')->toContain('throttle:dispute-photos')->not->toContain('auth:sanctum');
});
