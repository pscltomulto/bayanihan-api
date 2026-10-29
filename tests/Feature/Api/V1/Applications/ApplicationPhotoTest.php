<?php

use App\Enums\ApplicationsClosedReason;
use App\Models\Application;
use App\Models\ApplicationPhoto;
use App\Models\Task;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => A::boot());

function photoTask(): Task
{
    return A::task(T::poster(0));
}

/**
 * @param  list<UploadedFile>  $photos
 */
function applyWithPhotos($worker, Task $task, array $photos)
{
    return A::apply($worker, $task, ['photos' => $photos]);
}

it('stores up to 3 photos on the applications disk under applications/{ulid}/ and lists them by url and sort', function () {
    $task = photoTask();
    $worker = A::worker();

    $response = applyWithPhotos($worker, $task, [ImageFixtures::fakeJpeg(640, 480), ImageFixtures::fakeJpeg(320, 200, 'b.png'), ImageFixtures::fakeJpeg(100, 100)])->assertCreated();

    $application = Application::query()->where('worker_id', $worker->id)->sole();
    $rows = ApplicationPhoto::query()->where('application_id', $application->id)->orderBy('sort')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('sort')->all())->toBe([0, 1, 2])
        ->and($response->json('data.photos'))->toHaveCount(3);

    foreach ($rows as $i => $row) {
        expect($row->path)->toStartWith("applications/{$application->ulid}/")
            ->and($row->path)->toEndWith('.jpg')
            ->and(strlen(pathinfo($row->path, PATHINFO_FILENAME)))->toBe(40)
            ->and(array_keys($response->json("data.photos.{$i}")))->toEqualCanonicalizing(A::PHOTO_KEYS)
            ->and($response->json("data.photos.{$i}.sort"))->toBe($i);
        Storage::disk('applications')->assertExists($row->path);
    }

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('refuses a fourth photo with 422 and stores nothing', function () {
    $task = photoTask();
    $photos = array_map(fn () => ImageFixtures::fakeJpeg(80, 60), range(1, 4));

    $response = applyWithPhotos(A::worker(), $task, $photos);

    AuthFixtures::assertValidationError($response, 'photos');
    expect(Application::query()->count())->toBe(0)
        ->and(Storage::disk('applications')->allFiles())->toBe([])
        ->and($task->fresh()->applicant_count)->toBe(0);
});

it('follows the max_application_photos setting', function () {
    A::setLimit('max_application_photos', 1);
    $task = photoTask();

    AuthFixtures::assertValidationError(applyWithPhotos(A::worker(), $task, [ImageFixtures::fakeJpeg(80, 60), ImageFixtures::fakeJpeg(80, 60)]), 'photos');
    applyWithPhotos(A::worker(), $task, [ImageFixtures::fakeJpeg(80, 60)])->assertCreated();
});

it('stores a JPEG with no GPS or other EXIF', function () {
    $worker = A::worker();

    applyWithPhotos($worker, photoTask(), [ImageFixtures::jpegWithGps()])->assertCreated();

    $stored = Storage::disk('applications')->path(ApplicationPhoto::query()->sole()->path);
    $exif = @exif_read_data($stored);
    expect(getimagesize($stored)[2])->toBe(IMAGETYPE_JPEG)
        ->and(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude')
        ->and(is_array($exif) ? array_keys($exif['SECTIONS_FOUND'] ?? []) : [])->not->toContain('EXIF');
});

it('re-encodes a PNG as a JPEG', function () {
    applyWithPhotos(A::worker(), photoTask(), [ImageFixtures::fakeJpeg(120, 80, 'work.png')])->assertCreated();

    $stored = Storage::disk('applications')->path(ApplicationPhoto::query()->sole()->path);
    expect(getimagesize($stored)[2])->toBe(IMAGETYPE_JPEG);
});

it('refuses a file that is not a JPEG, PNG or WebP image with 422 on the item (:dataset)', function (Closure $file) {
    $response = applyWithPhotos(A::worker(), photoTask(), [$file()]);

    AuthFixtures::assertValidationError($response, 'photos.0');
    expect(Application::query()->count())->toBe(0)
        ->and(Storage::disk('applications')->allFiles())->toBe([]);
})->with([
    'a pdf' => [fn () => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')],
    'a gif' => [fn () => UploadedFile::fake()->image('work.gif', 60, 40)],
    'over 5 MB' => [fn () => UploadedFile::fake()->image('big.jpg', 200, 200)->size(5200)],
    'text renamed .jpg' => [fn () => UploadedFile::fake()->createWithContent('work.jpg', 'not an image at all')],
]);

it('refuses photos that is not a list of files with 422', function () {
    AuthFixtures::assertValidationError(A::apply(A::worker(), photoTask(), ['photos' => 'a.jpg']), 'photos');
});

it('deletes the stored files and the rows when a database write fails (:dataset)', function (string $table) {
    $task = photoTask();
    DB::beforeExecuting(function (string $sql) use ($table) {
        if (str_contains(strtolower($sql), "insert into `{$table}`")) {
            throw new RuntimeException('simulated database failure');
        }
    });

    applyWithPhotos(A::worker(), $task, [ImageFixtures::fakeJpeg(80, 60), ImageFixtures::fakeJpeg(80, 60)])->assertStatus(500);

    expect(Application::query()->count())->toBe(0)
        ->and(ApplicationPhoto::query()->count())->toBe(0)
        ->and(Storage::disk('applications')->allFiles())->toBe([])
        ->and($task->fresh()->applicant_count)->toBe(0);
})->with(['applications', 'application_photos']);

// --- the signed photo route ---------------------------------------------------------------

/**
 * @return array{0: string, 1: Application}
 */
function signedPhotoUrl(): array
{
    $worker = A::worker();
    $task = photoTask();
    $url = applyWithPhotos($worker, $task, [ImageFixtures::fakeJpeg(200, 100)])->assertCreated()->json('data.photos.0.url');

    return [$url, Application::query()->where('worker_id', $worker->id)->sole()];
}

it('serves the photo as image/jpeg from the signed url without a token', function () {
    [$url] = signedPhotoUrl();

    $response = $this->get($url);

    $response->assertOk();
    $base = $response->baseResponse;
    $body = $base instanceof BinaryFileResponse ? (string) file_get_contents($base->getFile()->getPathname()) : $response->streamedContent();
    expect($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($url)->not->toContain('/storage/')
        ->and(@getimagesizefromstring($body)[2] ?? null)->toBe(IMAGETYPE_JPEG);
});

it('signs the url for 30 minutes', function () {
    [$url] = signedPhotoUrl();

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBeGreaterThan(time() + 29 * 60)->toBeLessThanOrEqual(time() + 30 * 60 + 5)
        ->and($query)->toHaveKey('signature');
});

it('refuses the signed url after 31 minutes with 403', function () {
    [$url] = signedPhotoUrl();
    $this->get($url)->assertOk();

    $this->travel(31)->minutes();

    $this->get($url)->assertForbidden();
});

it('refuses an unsigned url, a tampered signature and a changed photo number with 403 (:dataset)', function (Closure $tamper) {
    [$url, $application] = signedPhotoUrl();

    $this->get($tamper($url, $application))->assertForbidden();
})->with([
    'no signature' => [fn (string $url) => explode('?', $url)[0]],
    'flipped signature' => [fn (string $url) => preg_replace('/signature=(.)/', 'signature='.'$1'.'0', $url)],
    'other photo number' => [fn (string $url) => preg_replace('#/photos/0#', '/photos/1', $url)],
    'later expiry' => [fn (string $url) => preg_replace('/expires=\d+/', 'expires='.(time() + 86400), $url)],
]);

it('answers 404 for a photo number that does not exist even with a valid signature', function () {
    [, $application] = signedPhotoUrl();
    $url = URL::temporarySignedRoute('api.v1.applications.photos.show', now()->addMinutes(30), ['application' => $application->ulid, 'sort' => 7]);

    $this->get($url)->assertNotFound();
});

it('does not serve a photo of one application through the signature of another', function () {
    [$url] = signedPhotoUrl();
    [, $other] = signedPhotoUrl();
    $swapped = preg_replace('#/applications/[0-9A-Za-z]{26}/#', "/applications/{$other->ulid}/", $url);

    $this->get($swapped)->assertForbidden();
});

it('puts a signed url, not a path, in what the poster and the applicant see', function () {
    $worker = A::worker();
    $task = photoTask();
    $applicationUlid = applyWithPhotos($worker, $task, [ImageFixtures::fakeJpeg(200, 100)])->assertCreated()->json('data.ulid');

    $asWorker = A::show($worker, $applicationUlid)->assertOk();
    $asPoster = A::applicants($task->poster, $task)->assertOk();

    foreach ([$asWorker->json('data.photos.0.url'), $asPoster->json('data.0.photos.0.url')] as $url) {
        expect($url)->toContain('signature=')->toContain('expires=');
    }
    expect($asWorker->getContent())->not->toContain('"path"')->not->toContain("applications/{$applicationUlid}/");
});

it('issues no url to anyone but the poster and the applicant', function () {
    $worker = A::worker();
    $task = photoTask();
    $applicationUlid = applyWithPhotos($worker, $task, [ImageFixtures::fakeJpeg(200, 100)])->assertCreated()->json('data.ulid');
    $stranger = A::worker();

    assertErrorShape(A::show($stranger, $applicationUlid), 404, 'NOT_FOUND');
    assertErrorShape(A::applicants($stranger, $task), 403, 'FORBIDDEN');
});

it('refuses an apply to a closed task before reading any photo (code LOW-7)', function () {
    $task = A::task(T::poster(0), ['applications_open' => false, 'applications_closed_reason' => ApplicationsClosedReason::PosterClosed]);
    $unreadable = UploadedFile::fake()->createWithContent('work.jpg', "\xFF\xD8\xFF\xE0".str_repeat("\0", 64));

    $response = applyWithPhotos(A::worker(), $task, [$unreadable]);

    assertErrorShape($response, 409, 'APPLICATIONS_CLOSED');
    expect(Storage::disk('applications')->allFiles())->toBe([]);
});

it('limits the signed photo route to 60 requests a minute (security L4)', function () {
    [$url] = signedPhotoUrl();

    foreach (range(1, 60) as $i) {
        $this->get($url)->assertOk();
    }

    $this->get($url)->assertStatus(429);
});

it('counts the photo limit per application, so another application\'s photos still load (security LOW-4)', function () {
    [$url] = signedPhotoUrl();
    [$other] = signedPhotoUrl();

    foreach (range(1, 60) as $i) {
        $this->get($url)->assertOk();
    }

    $this->get($url)->assertStatus(429);
    $this->get($other)->assertOk();
});
