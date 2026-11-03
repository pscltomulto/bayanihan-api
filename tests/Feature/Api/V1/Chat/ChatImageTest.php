<?php

use App\Models\Task;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApplicationFixtures;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8: one image per chat message, re-encoded to JPEG without EXIF on
| the private chat disk, served only by a 30-minute signed URL.
*/

beforeEach(fn () => W::boot('tasks.messages.store', 'tasks.messages.index', 'tasks.messages.image'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function imageWorld(): array
{
    [$poster, $worker] = W::pair();

    return ['poster' => $poster, 'worker' => $worker, 'task' => W::assigned($poster, $worker)];
}

function chatImageBody(Response $response): string
{
    return $response instanceof BinaryFileResponse ? (string) file_get_contents($response->getFile()->getPathname()) : (string) $response->getContent();
}

it('sends an image message with 201, type image, the caption and a signed url', function () {
    $w = imageWorld();

    $response = W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(640, 480), 'body' => 'Tapos na po'])->assertCreated();

    $data = $response->json('data');
    $row = DB::table('chat_messages')->sole();
    expect(array_keys($data))->toEqualCanonicalizing(W::CHAT_MESSAGE_KEYS)
        ->and($data['type'])->toBe('image')
        ->and($data['body'])->toBe('Tapos na po')
        ->and($data['image_url'])->toContain('signature=')->toContain('expires=')
        ->and($row->image_path)->toStartWith("chat/{$w['task']->ulid}/")
        ->and($row->image_path)->toEndWith('.jpg')
        ->and(strlen(pathinfo($row->image_path, PATHINFO_FILENAME)))->toBe(40)
        ->and((string) $response->getContent())->not->toContain($row->image_path);
    Storage::disk('chat')->assertExists($row->image_path);
    expect(Storage::disk('public')->allFiles())->toBe([]);
    W::assertPrivate($response);
});

it('sends an image without a caption', function () {
    $w = imageWorld();

    $response = W::send($w['poster'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->assertCreated();

    expect($response->json('data.body'))->toBeNull()
        ->and($response->json('data.type'))->toBe('image');
});

it('serves the image as a JPEG from the signed url without a token', function () {
    $w = imageWorld();
    $url = W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->json('data.image_url');

    $response = ApplicationFixtures::guest()->get($url);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and(@getimagesizefromstring(chatImageBody($response->baseResponse))[2] ?? null)->toBe(IMAGETYPE_JPEG);
});

it('signs the image url for 30 minutes and refuses it after 31', function () {
    $w = imageWorld();
    $url = W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->json('data.image_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBeGreaterThan(time() + 29 * 60)->toBeLessThanOrEqual(time() + 30 * 60 + 5);

    $this->travel(31)->minutes();
    $this->get($url)->assertForbidden();
});

it('refuses an unsigned or tampered image url with 403 (:dataset)', function (Closure $tamper) {
    $w = imageWorld();
    $url = W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->json('data.image_url');

    $this->get($tamper($url))->assertForbidden();
})->with([
    'no signature' => [fn (string $url) => explode('?', $url)[0]],
    'flipped signature' => [fn (string $url) => preg_replace('/signature=(.)/', 'signature=$1'.'0', $url)],
    'later expiry' => [fn (string $url) => preg_replace('/expires=\d+/', 'expires='.(time() + 86400), $url)],
]);

it('answers 404 for a text message image even with a valid signature', function () {
    $w = imageWorld();
    $ulid = W::say($w['worker'], $w['task'], 'Walang larawan')->json('data.ulid');

    $this->get(URL::temporarySignedRoute('api.v1.tasks.messages.image', now()->addMinutes(30), ['task' => $w['task']->ulid, 'message' => $ulid]))->assertNotFound();
});

it('does not serve a message image through another task in the url', function () {
    $w = imageWorld();
    $other = imageWorld();
    $ulid = W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->json('data.ulid');

    $this->get(URL::temporarySignedRoute('api.v1.tasks.messages.image', now()->addMinutes(30), ['task' => $other['task']->ulid, 'message' => $ulid]))->assertNotFound();
});

it('stores the image without GPS or any EXIF', function () {
    $w = imageWorld();

    W::send($w['worker'], $w['task'], ['image' => ImageFixtures::jpegWithGps()])->assertCreated();

    $stored = Storage::disk('chat')->path((string) DB::table('chat_messages')->value('image_path'));
    $exif = @exif_read_data($stored);
    expect(getimagesize($stored)[2])->toBe(IMAGETYPE_JPEG)
        ->and(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude')
        ->and(is_array($exif) ? array_keys($exif['SECTIONS_FOUND'] ?? []) : [])->not->toContain('EXIF');
});

it('refuses a file that is not a JPEG, PNG or WebP image up to 5 MB with 422 on image (:dataset)', function (Closure $file) {
    $w = imageWorld();

    AuthFixtures::assertValidationError(W::send($w['worker'], $w['task'], ['image' => $file()]), 'image');
    expect(DB::table('chat_messages')->count())->toBe(0)
        ->and(Storage::disk('chat')->allFiles())->toBe([]);
})->with([
    'a pdf' => [fn () => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')],
    'a gif' => [fn () => UploadedFile::fake()->image('work.gif', 60, 40)],
    'over 5 MB' => [fn () => UploadedFile::fake()->image('big.jpg', 200, 200)->size(5200)],
    'text renamed .jpg' => [fn () => UploadedFile::fake()->createWithContent('work.jpg', 'not an image at all')],
]);

it('deletes the stored file when the insert fails', function () {
    $w = imageWorld();
    DB::beforeExecuting(function (string $sql) {
        if (str_contains(strtolower($sql), 'insert into `chat_messages`')) {
            throw new RuntimeException('simulated database failure');
        }
    });

    W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->assertStatus(500);

    expect(DB::table('chat_messages')->count())->toBe(0)
        ->and(Storage::disk('chat')->allFiles())->toBe([]);
});

it('deletes the stored file when the chat is locked', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 8);

    assertErrorShape(W::send($worker, $task, ['image' => ImageFixtures::fakeJpeg(200, 100)]), 409, 'CHAT_LOCKED');
    expect(Storage::disk('chat')->allFiles())->toBe([]);
});

it('lists image messages with a fresh signed url to both sides', function () {
    $w = imageWorld();
    W::send($w['worker'], $w['task'], ['image' => ImageFixtures::fakeJpeg(200, 100)])->assertCreated();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $url = W::messages($viewer, $w['task'])->assertOk()->json('data.0.image_url');
        expect($url)->toContain('signature=');
        $this->get($url)->assertOk();
    }
});
