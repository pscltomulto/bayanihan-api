<?php

use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.photos.store'));

function uploadTaskPhoto(User $user, Task|string $task, ?UploadedFile $file = null)
{
    app('auth')->forgetGuards();
    $ulid = $task instanceof Task ? $task->ulid : $task;

    return test()->withToken(AuthFixtures::token($user))
        ->post("/api/v1/tasks/{$ulid}/photos", ['photo' => $file ?? ImageFixtures::fakeJpeg(640, 480)], ['Accept' => 'application/json']);
}

it('stores the photo on the public disk under tasks/{ulid}/ with a random 40 character name and returns it', function () {
    $poster = T::poster(0);
    $task = T::task($poster);

    $response = uploadTaskPhoto($poster, $task, ImageFixtures::fakeJpeg(640, 480, 'my-house.jpg'))->assertCreated();

    $photo = TaskPhoto::query()->where('task_id', $task->id)->sole();
    expect($photo->kind)->toBe(TaskPhotoKind::Task)
        ->and($photo->sort)->toBe(0)
        ->and($photo->path)->toStartWith("tasks/{$task->ulid}/")
        ->and($photo->path)->toEndWith('.jpg')
        ->and(strlen(pathinfo($photo->path, PATHINFO_FILENAME)))->toBe(40)
        ->and($response->json('data.url'))->toBe(Storage::disk('public')->url($photo->path))
        ->and($response->json('data.sort'))->toBe(0)
        ->and($response->json('data'))->not->toHaveKeys(['id', 'task_id', 'path', 'kind']);
    Storage::disk('public')->assertExists($photo->path);
});

it('stores a JPEG with no GPS or other EXIF', function () {
    $poster = T::poster(0);
    $task = T::task($poster);

    uploadTaskPhoto($poster, $task, ImageFixtures::jpegWithGps())->assertCreated();

    $stored = Storage::disk('public')->path(TaskPhoto::query()->where('task_id', $task->id)->sole()->path);
    $exif = @exif_read_data($stored);
    expect(getimagesize($stored)[2])->toBe(IMAGETYPE_JPEG)
        ->and(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude')
        ->and(is_array($exif) ? array_keys($exif['SECTIONS_FOUND'] ?? []) : [])->not->toContain('EXIF');
});

it('re-encodes png and webp uploads as .jpg and accepts all three formats', function (string $name) {
    $poster = T::poster(0);
    $task = T::task($poster);

    uploadTaskPhoto($poster, $task, ImageFixtures::fakeJpeg(300, 200, $name))->assertCreated();

    $path = TaskPhoto::query()->where('task_id', $task->id)->sole()->path;
    expect($path)->toEndWith('.jpg')
        ->and(getimagesize(Storage::disk('public')->path($path))[2])->toBe(IMAGETYPE_JPEG);
})->with(['photo.jpg', 'photo.png', 'photo.webp']);

it('scales the longest side down to 1600', function () {
    $poster = T::poster(0);
    $task = T::task($poster);

    uploadTaskPhoto($poster, $task, ImageFixtures::fakeJpeg(2400, 1200))->assertCreated();

    $size = getimagesize(Storage::disk('public')->path(TaskPhoto::query()->where('task_id', $task->id)->sole()->path));
    expect([$size[0], $size[1]])->toBe([1600, 800]);
});

it('gives each new photo the next sort number 0 to 3', function () {
    $poster = T::poster(0);
    $task = T::task($poster);

    $sorts = array_map(fn () => uploadTaskPhoto($poster, $task)->assertCreated()->json('data.sort'), range(1, 4));

    expect($sorts)->toBe([0, 1, 2, 3]);
});

it('gives the next free sort number when earlier ones are taken', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    TaskPhoto::factory()->create(['task_id' => $task->id, 'sort' => 0]);
    TaskPhoto::factory()->create(['task_id' => $task->id, 'sort' => 2]);

    expect(uploadTaskPhoto($poster, $task)->assertCreated()->json('data.sort'))->toBe(1);
});

it('refuses the 5th photo with 409 LIMIT_REACHED and stores no file', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    foreach (range(1, 4) as $i) {
        uploadTaskPhoto($poster, $task)->assertCreated();
    }

    $response = uploadTaskPhoto($poster, $task);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toBe(['limit' => 'max_task_photos', 'max' => 4])
        ->and(TaskPhoto::query()->where('task_id', $task->id)->count())->toBe(4)
        ->and(Storage::disk('public')->allFiles())->toHaveCount(4);
});

it('reads the photo limit from the limits setting', function () {
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['max_task_photos' => 2] + $limits->value])->save();
    Settings::flush();
    $poster = T::poster(0);
    $task = T::task($poster);

    uploadTaskPhoto($poster, $task)->assertCreated();
    uploadTaskPhoto($poster, $task)->assertCreated();

    assertErrorShape(uploadTaskPhoto($poster, $task), 409, 'LIMIT_REACHED');
});

it('only counts task photos of this task toward the limit', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    foreach (range(0, 3) as $sort) {
        TaskPhoto::factory()->create(['task_id' => T::task($poster)->id, 'sort' => $sort]);
    }
    TaskPhoto::factory()->create(['task_id' => $task->id, 'kind' => TaskPhotoKind::Proof, 'sort' => 0]);

    uploadTaskPhoto($poster, $task)->assertCreated();
});

it('allows the poster to add photos to a held task', function () {
    $poster = T::poster(0);
    $task = T::task($poster, ['moderation' => TaskModeration::Held]);

    uploadTaskPhoto($poster, $task)->assertCreated();
});

it('refuses a user who is not the poster with 403', function () {
    $task = T::task(T::poster(0));

    uploadTaskPhoto(T::viewer(), $task)->assertForbidden();

    expect(TaskPhoto::query()->count())->toBe(0)->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('answers 404 to a stranger on a held task and to an unknown task', function () {
    $held = T::task(T::poster(0), ['moderation' => TaskModeration::Held]);
    $stranger = T::viewer();

    uploadTaskPhoto($stranger, $held)->assertNotFound();
    uploadTaskPhoto($stranger, '01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
});

it('refuses a task that is no longer open with 409 INVALID_TRANSITION (:dataset)', function (TaskStatus $status) {
    $poster = T::poster(0);
    $task = T::task($poster, ['status' => $status, 'worker_id' => $status === TaskStatus::Cancelled ? null : T::viewer()->id]);

    $response = uploadTaskPhoto($poster, $task);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors.status'))->toBe($status->value)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([TaskStatus::Cancelled, TaskStatus::Assigned, TaskStatus::Completed]);

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    $poster->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(uploadTaskPhoto($poster, $task), 403, 'ACCOUNT_SUSPENDED');
});

it('rejects a missing, non-image or oversized file with 422 on photo', function (string $kind) {
    $poster = T::poster(0);
    $task = T::task($poster);
    app('auth')->forgetGuards();
    $payload = match ($kind) {
        'missing' => [],
        'pdf' => ['photo' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')],
        'over 5 MB' => ['photo' => UploadedFile::fake()->image('big.jpg')->size(5121)],
    };

    $response = $this->withToken(AuthFixtures::token($poster))->post("/api/v1/tasks/{$task->ulid}/photos", $payload, ['Accept' => 'application/json']);

    AuthFixtures::assertValidationError($response, 'photo');
    expect(TaskPhoto::query()->count())->toBe(0);
})->with(['missing', 'pdf', 'over 5 MB']);

it('deletes the stored file when the database write fails', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    DB::beforeExecuting(function (string $sql) {
        if (str_contains(strtolower($sql), 'insert into `task_photos`')) {
            throw new RuntimeException('simulated database failure');
        }
    });

    uploadTaskPhoto($poster, $task)->assertStatus(500);

    expect(TaskPhoto::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('throttles photo uploads to 30 per user per hour', function () {
    $poster = T::poster(0);
    $task = T::task($poster);

    foreach (range(1, 30) as $i) {
        $status = uploadTaskPhoto($poster, $task, ImageFixtures::fakeJpeg(40, 30))->getStatusCode();
        expect($status)->toBe($i <= 4 ? 201 : 409);
    }

    AuthFixtures::assertThrottled(uploadTaskPhoto($poster, $task, ImageFixtures::fakeJpeg(40, 30)));
    $other = T::poster(0);
    expect(uploadTaskPhoto($other, T::task($other))->getStatusCode())->toBe(201);
});
