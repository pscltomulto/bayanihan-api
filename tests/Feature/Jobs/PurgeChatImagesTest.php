<?php

use App\Enums\ChatMessageType;
use App\Jobs\PurgeChatImages;
use App\Models\ChatMessage;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\ImageFixtures;
use Tests\Support\TrustFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Owner decision, fix round 1 (J): chat images are deleted
| timers.chat_image_purge_days (30) after the task ended. The message row
| stays, type image with image_url null, which the app shows as "image removed".
*/

beforeEach(fn () => W::boot('tasks.messages.index', 'tasks.messages.image'));

function chatImage(Task $task, User $sender, ?int $workerId = null, ?string $caption = 'Tapos na po'): ChatMessage
{
    $path = "chat/{$task->ulid}/".Str::random(40).'.jpg';
    Storage::disk('chat')->put($path, ImageFixtures::jpegBytes(ImageFixtures::markedImage()));

    return W::chat($task, $sender, $caption, ['type' => ChatMessageType::Image->value, 'image_path' => $path] + ($workerId === null ? [] : ['worker_id' => $workerId]));
}

function purgeChatImages(): void
{
    app()->call([new PurgeChatImages, 'handle']);
}

function cancelledAgo(User $poster, User $worker, int $days): Task
{
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['status' => 'cancelled', 'cancelled_at' => now()->subDays($days)]);

    return $task->fresh();
}

it('deletes the image file of a task completed 31 days ago and keeps the message as type image without a url', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $image = chatImage($task, $worker);
    $text = W::chat($task, $poster, 'Salamat po!');

    purgeChatImages();

    Storage::disk('chat')->assertMissing($image->image_path);
    $row = $image->fresh();
    expect($row)->not->toBeNull()
        ->and($row->image_path)->toBeNull()
        ->and($row->type)->toBe(ChatMessageType::Image)
        ->and($row->body)->toBe('Tapos na po')
        ->and($text->fresh()->body)->toBe('Salamat po!');

    $message = collect(W::messages($poster, $task)->assertOk()->json('data'))->firstWhere('ulid', $image->ulid);
    expect($message['type'])->toBe('image')
        ->and($message['image_url'])->toBeNull()
        ->and($message['body'])->toBe('Tapos na po');
});

it('purges the images of a task cancelled 31 days ago too', function () {
    [$poster, $worker] = W::pair();
    $task = cancelledAgo($poster, $worker, 31);
    $image = chatImage($task, $poster);

    purgeChatImages();

    Storage::disk('chat')->assertMissing($image->image_path);
    expect($image->fresh()->image_path)->toBeNull();
});

it('keeps the images of a task that ended 29 days ago and of a task still in progress', function () {
    [$poster, $worker] = W::pair();
    $recent = chatImage(W::completedAgo($poster, $worker, 29), $worker);
    $live = chatImage(W::started($poster, A::worker()), $poster);

    purgeChatImages();

    foreach ([$recent, $live] as $image) {
        Storage::disk('chat')->assertExists($image->image_path);
        expect($image->fresh()->image_path)->toBe($image->image_path);
    }
});

it('keeps the images of a disputed task whose :dataset', function (string $column) {
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['status' => 'disputed', $column => now()->subDays(31)]);
    $image = chatImage($task->fresh(), $worker);

    purgeChatImages();

    Storage::disk('chat')->assertExists($image->image_path);
    expect($image->fresh()->image_path)->toBe($image->image_path);
})->with([
    'completed_at is 31 days old' => 'completed_at',
    'cancelled_at is 31 days old' => 'cancelled_at',
]);

it('purges the images of a released pairing on the same task', function () {
    [$poster, $worker] = W::pair();
    $released = A::worker();
    $task = W::completedAgo($poster, $worker, 31);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $released->id]);
    $old = chatImage($task, $released, $released->id);
    $current = chatImage($task, $worker);

    purgeChatImages();

    foreach ([$old, $current] as $image) {
        Storage::disk('chat')->assertMissing($image->image_path);
        expect($image->fresh()->image_path)->toBeNull();
    }
});

it('follows timers.chat_image_purge_days', function () {
    W::setSetting('timers', 'chat_image_purge_days', 10);
    [$poster, $worker] = W::pair();
    $old = chatImage(W::completedAgo($poster, $worker, 11), $worker);
    $kept = chatImage(W::completedAgo($poster, A::worker(), 9), $poster);

    purgeChatImages();

    expect($old->fresh()->image_path)->toBeNull()
        ->and($kept->fresh()->image_path)->not->toBeNull();
});

it('refuses to run without the setting instead of purging every ended chat', function () {
    $timers = DB::table('settings')->where('key', 'timers')->value('value');
    $without = json_decode((string) $timers, true);
    unset($without['chat_image_purge_days']);
    DB::table('settings')->where('key', 'timers')->update(['value' => json_encode($without)]);
    Settings::flush();
    [$poster, $worker] = W::pair();
    $image = chatImage(W::completedAgo($poster, $worker, 1), $worker);

    expect(fn () => purgeChatImages())->toThrow(RuntimeException::class);
    expect($image->fresh()->image_path)->not->toBeNull();
    Storage::disk('chat')->assertExists($image->image_path);
});

it('answers 404 on the signed url of a purged image', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $image = chatImage($task, $worker);
    $url = URL::temporarySignedRoute('api.v1.tasks.messages.image', now()->addMinutes(30), ['task' => $task->ulid, 'message' => $image->ulid]);
    $this->get($url)->assertOk();

    purgeChatImages();

    $this->get($url)->assertNotFound();
});

it('changes nothing when it runs a second time', function () {
    [$poster, $worker] = W::pair();
    chatImage(W::completedAgo($poster, $worker, 31), $worker);
    chatImage(W::completedAgo($poster, A::worker(), 5), $poster);
    purgeChatImages();
    $rows = DB::table('chat_messages')->orderBy('id')->get(['id', 'type', 'body', 'image_path'])->all();
    $files = Storage::disk('chat')->allFiles();

    purgeChatImages();

    expect(DB::table('chat_messages')->orderBy('id')->get(['id', 'type', 'body', 'image_path'])->all())->toEqual($rows)
        ->and(Storage::disk('chat')->allFiles())->toBe($files)
        ->and($files)->toHaveCount(1);
});

it('keeps the path of an image whose file it could not delete and reports it', function () {
    Exceptions::fake();
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $deletable = chatImage($task, $worker);
    $stuck = chatImage($task, $poster);
    $disk = Storage::disk('chat');
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('delete')->andReturnUsing(function (string|array $paths) use ($disk, $stuck): bool {
        $ok = true;

        foreach ((array) $paths as $path) {
            $ok = $path === $stuck->image_path ? false : $disk->delete($path) && $ok;
        }

        return $ok;
    });
    Storage::set('chat', $failing);

    purgeChatImages();

    expect($deletable->fresh()->image_path)->toBeNull()
        ->and($stuck->fresh()->image_path)->toBe($stuck->image_path);
    $disk->assertExists($stuck->image_path);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'chat image'));
});

it('never touches text messages, the pin or money of an ended task', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    W::chat($task, $poster, 'Salamat po!');
    $before = [
        DB::table('task_locations')->where('task_id', $task->id)->first(),
        DB::table('wallets')->orderBy('user_id')->get()->all(),
        DB::table('ledger_entries')->count(),
        DB::table('chat_messages')->where('type', '!=', 'image')->orderBy('id')->get()->all(),
    ];

    chatImage($task, $worker);
    purgeChatImages();

    expect([
        DB::table('task_locations')->where('task_id', $task->id)->first(),
        DB::table('wallets')->orderBy('user_id')->get()->all(),
        DB::table('ledger_entries')->count(),
        DB::table('chat_messages')->where('type', '!=', 'image')->orderBy('id')->get()->all(),
    ])->toEqual($before);
});

// --- Phase 7 (plan task 9, Q19): an open report keeps the evidence -----------------

it('keeps every chat image of a task with an open report on the task', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $images = [chatImage($task, $worker), chatImage($task, $poster)];
    TrustFixtures::reportRow(A::worker(), 'task', $task->id, $poster->id);

    purgeChatImages();

    foreach ($images as $image) {
        Storage::disk('chat')->assertExists($image->image_path);
        expect($image->fresh()->image_path)->toBe($image->image_path);
    }
});

it('keeps every chat image of a task with an open report on one of its chat messages', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $reported = W::chat($task, $worker, 'Bayad sa labas');
    $images = [chatImage($task, $worker), chatImage($task, $poster)];
    TrustFixtures::reportRow($poster, 'chat_message', $reported->id, $worker->id);

    purgeChatImages();

    foreach ($images as $image) {
        expect($image->fresh()->image_path)->toBe($image->image_path);
    }
});

it('purges the images once the report on the task is :dataset', function (string $status) {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $image = chatImage($task, $worker);
    $report = TrustFixtures::reportRow(A::worker(), 'task', $task->id, $poster->id);
    purgeChatImages();
    expect($image->fresh()->image_path)->not->toBeNull();

    DB::table('reports')->where('id', $report)->update(['status' => $status, 'reviewed_at' => now()]);
    purgeChatImages();

    Storage::disk('chat')->assertMissing($image->image_path);
    expect($image->fresh()->image_path)->toBeNull();
})->with(['dismissed', 'actioned']);

it('purges despite an open report on one of the parties (type user, Q19)', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $image = chatImage($task, $worker);
    TrustFixtures::reportRow($poster, 'user', $worker->id, $worker->id);
    TrustFixtures::reportRow($worker, 'user', $poster->id, $poster->id);

    purgeChatImages();

    expect($image->fresh()->image_path)->toBeNull();
});

it('purges a task whose open report is on another task or another task\'s message', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $image = chatImage($task, $worker);
    $other = W::completedAgo($poster, A::worker(), 31);
    $otherMessage = W::chat($other, $poster, 'Iba ito');
    TrustFixtures::reportRow(A::worker(), 'task', $other->id, $poster->id);
    TrustFixtures::reportRow($other->worker, 'chat_message', $otherMessage->id, $poster->id);

    purgeChatImages();

    expect($image->fresh()->image_path)->toBeNull();
});

it('does not mistake a report on a user whose id equals the task id for a task report', function () {
    [$poster, $worker] = W::pair();
    $task = W::completedAgo($poster, $worker, 31);
    $image = chatImage($task, $worker);
    DB::table('reports')->insert([
        'reporter_id' => $poster->id, 'reportable_type' => 'user', 'reportable_id' => $task->id, 'reported_user_id' => $worker->id,
        'reason' => 'scam', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
    ]);

    purgeChatImages();

    expect($image->fresh()->image_path)->toBeNull();
});
