<?php

use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Queries\Admin\TaskLedgerQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 9, Q14: Admin/Tasks/Show (props task, location — the exact pin
| and landmark, owner and admin only, logged (owner decision, fix round 1) —,
| poster, worker, applications,
| dispute, ledger — owner and admin only, each group with its legs —,
| can_remove, own_account) and Admin/Tasks/Chat at /admin/tasks/{ulid}/chat
| (prop messages [{ulid, side, body, flagged, created_at}]). The chat is
| readable only while a dispute or a report on the task or one of its
| messages is open, or within 30 days after a ruling; each opening writes a
| sensitive_view log. The staff member's own task is refused like any other
| action on it.
*/

beforeEach(function () {
    R::boot();
    [$this->poster, $this->worker] = R::pair();
    $this->task = W::assigned($this->poster, $this->worker);
});

function chatUrl($task): string
{
    return "/admin/tasks/{$task->ulid}/chat";
}

it('renders the task page in every status (:dataset)', function (TaskStatus $status) {
    DB::table('tasks')->where('id', $this->task->id)->update(['status' => $status->value]);

    $response = AF::get(AF::staff('moderator'), "/admin/tasks/{$this->task->ulid}");

    AF::assertPage($response, 'Admin/Tasks/Show');
    expect(AF::props($response)['task']['status'])->toBe($status->value);
})->with(TaskStatus::cases());

it('shows the exact pin and landmark to owner and admin (:dataset)', function (string $role) {
    $location = AF::props(AF::get(AF::staff($role), "/admin/tasks/{$this->task->ulid}"))['location'];

    expect($location['lat'])->toEqualWithDelta(T::PIN_LAT, 0.000001)
        ->and($location['lng'])->toEqualWithDelta(T::PIN_LNG, 0.000001)
        ->and($location['landmark'])->toBe(T::LANDMARK);
})->with(['owner', 'admin']);

it('never sends a moderator the exact pin or landmark, and logs no view', function () {
    $response = AF::get(AF::staff('moderator'), "/admin/tasks/{$this->task->ulid}");

    AF::assertPage($response, 'Admin/Tasks/Show');
    expect(array_key_exists('location', AF::props($response)))->toBeFalse()
        ->and(AF::propsJson($response))->not->toContain((string) T::PIN_LAT)->not->toContain((string) T::PIN_LNG)->not->toContain(T::LANDMARK)
        ->and(AF::sensitiveViews())->toBe(0);
});

it('writes one sensitive_view on the task each time owner or admin open the page with the pin (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    AF::get($staff, "/admin/tasks/{$this->task->ulid}")->assertOk();
    AF::get($staff, "/admin/tasks/{$this->task->ulid}")->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['task'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$this->task->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$staff->id]);
})->with(['owner', 'admin']);

it('sends staff linked to a party no pin and logs no view', function () {
    $response = AF::get(AF::staff('owner', linked: $this->poster), "/admin/tasks/{$this->task->ulid}");

    expect(array_key_exists('location', AF::props($response)))->toBeFalse()
        ->and(AF::propsJson($response))->not->toContain(T::LANDMARK)
        ->and(AF::sensitiveViews())->toBe(0);
});

it('shows the task\'s ledger groups to owner and admin, each summing to zero', function (string $role) {
    $ledger = AF::props(AF::get(AF::staff($role), "/admin/tasks/{$this->task->ulid}"))['ledger'];

    expect($ledger)->not->toBeEmpty();

    foreach ($ledger as $group) {
        expect(array_sum(array_column($group['legs'], 'amount')))->toBe(0);
    }
})->with(['owner', 'admin']);

it('builds the ledger with the container\'s TaskLedgerQuery', function () {
    app()->instance(TaskLedgerQuery::class, new class extends TaskLedgerQuery
    {
        public function groups(Task $task): array
        {
            return [['group_ulid' => 'from-the-container', 'legs' => []]];
        }
    });

    $ledger = AF::props(AF::get(AF::staff('owner'), "/admin/tasks/{$this->task->ulid}"))['ledger'];

    expect($ledger)->toBe([['group_ulid' => 'from-the-container', 'legs' => []]]);
});

it('sends a moderator no ledger', function () {
    $response = AF::get(AF::staff('moderator'), "/admin/tasks/{$this->task->ulid}");

    expect(array_key_exists('ledger', AF::props($response)))->toBeFalse();
    AF::assertNoKeys($response, AF::MONEY_KEYS);
});

it('offers removal only to owner and admin on an open task', function (string $role, string $status, bool $can) {
    $task = $status === 'open' ? A::lockedTask($this->poster, 100) : $this->task;

    expect(AF::props(AF::get(AF::staff($role), "/admin/tasks/{$task->ulid}"))['can_remove'])->toBe($can);
})->with([
    ['owner', 'open', true], ['admin', 'open', true], ['moderator', 'open', false], ['admin', 'assigned', false],
]);

it('marks the staff member\'s own task', function () {
    expect(AF::props(AF::get(AF::staff('admin', linked: $this->worker), "/admin/tasks/{$this->task->ulid}"))['own_account'])->toBeTrue();
});

// --- chat transcript -------------------------------------------------------------------

it('opens the chat while a dispute on the task is open and logs the view', function () {
    W::chat($this->task, $this->poster, 'Nasaan ka na po?');
    W::chat($this->task, $this->worker, 'Papunta na po.', ['flagged' => true]);
    R::disputeRow($this->task);
    $staff = AF::staff('moderator');

    $response = AF::get($staff, chatUrl($this->task));

    AF::assertPage($response, 'Admin/Tasks/Chat');
    $messages = AF::props($response)['messages'];
    expect(array_column($messages, 'body'))->toContain('Nasaan ka na po?')->toContain('Papunta na po.')
        ->and(collect($messages)->firstWhere('body', 'Papunta na po.')['flagged'])->toBeTrue()
        ->and(AF::sensitiveViews($this->task))->toBe(1);
});

it('opens the chat while a report on the task or on one of its messages is open (:dataset)', function (string $on) {
    $message = W::chat($this->task, $this->worker, 'Bastos na mensahe');
    $on === 'task'
        ? R::reportRow(T::poster(0, 2), 'task', $this->task->id, $this->poster->id)
        : R::reportRow($this->poster, 'chat_message', $message->id, $this->worker->id);

    AF::assertPage(AF::get(AF::staff('admin'), chatUrl($this->task)), 'Admin/Tasks/Chat');
})->with(['task', 'message']);

it('opens the chat up to 30 days after a ruling and refuses it after', function () {
    $dispute = R::resolvedDispute($this->task);
    $staff = AF::staff('admin');

    DB::table('disputes')->where('id', $dispute->id)->update(['resolved_at' => now()->subDays(29)]);
    AF::assertPage(AF::get($staff, chatUrl($this->task)), 'Admin/Tasks/Chat');

    DB::table('disputes')->where('id', $dispute->id)->update(['resolved_at' => now()->subDays(31)]);
    AF::assertForbidden(AF::get($staff, chatUrl($this->task)));
});

it('refuses the chat with no open dispute or report, and logs nothing', function () {
    W::chat($this->task, $this->poster, 'Salamat po!');
    R::reportRow(T::poster(0, 2), 'task', $this->task->id, $this->poster->id, 'dismissed');

    AF::assertForbidden(AF::get(AF::staff('owner'), chatUrl($this->task)));

    expect(AF::sensitiveViews())->toBe(0);
});

it('refuses staff the chat of their own task', function () {
    R::disputeRow($this->task);

    AF::assertSelfRefused(AF::get(AF::staff('owner', linked: $this->poster), chatUrl($this->task)));

    expect(AF::sensitiveViews())->toBe(0);
});

it('refuses staff linked to a released former worker the task chat and logs nothing, while unrelated staff still read it', function () {
    $former = T::poster(0, 2);
    W::chat($this->task, $former, 'Pasensya po, hindi na ako makakapunta.', ['worker_id' => $former->id]);
    W::chat($this->task, $this->worker, 'Ako na po ang bahala.');
    R::disputeRow($this->task);

    AF::assertSelfRefused(AF::get(AF::staff('owner', linked: $former), chatUrl($this->task)));
    expect(AF::sensitiveViews())->toBe(0);

    AF::assertPage(AF::get(AF::staff('moderator'), chatUrl($this->task)), 'Admin/Tasks/Chat');
    expect(AF::sensitiveViews($this->task))->toBe(1);
});

it('offers staff linked to a released former worker no chat link on the task page', function () {
    $former = T::poster(0, 2);
    W::chat($this->task, $former, 'Pasensya po.', ['worker_id' => $former->id]);
    R::disputeRow($this->task);

    $own = AF::props(AF::get(AF::staff('admin', linked: $former), "/admin/tasks/{$this->task->ulid}"));
    $other = AF::props(AF::get(AF::staff('admin'), "/admin/tasks/{$this->task->ulid}"));

    expect($own['chat_open'])->toBeFalse()
        ->and($own['own_chat'])->toBeTrue()
        ->and($own['own_account'])->toBeFalse()
        ->and($other['chat_open'])->toBeTrue()
        ->and($other['own_chat'])->toBeFalse();
});

// --- work photos -----------------------------------------------------------------------

it('streams a task\'s start and proof photos to every staff role, never cached (:dataset)', function (string $role) {
    Storage::fake('proofs');
    $before = W::workPhotos($this->task, TaskPhotoKind::Before, 1)[0];
    $proof = W::workPhotos($this->task, TaskPhotoKind::Proof, 2)[1];

    foreach (['before-0' => $before, 'proof-1' => $proof] as $name => $photo) {
        $response = AF::get(AF::staff($role), "/admin/tasks/{$this->task->ulid}/photos/{$name}");

        $response->assertOk();
        expect($response->streamedContent() ?: $response->getContent())->toBe(Storage::disk('proofs')->get($photo->path))
            ->and($response->headers->get('Content-Type'))->toBe('image/jpeg')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
            ->and($response->headers->get('Content-Disposition'))->toStartWith('inline');
    }
})->with(AF::ROLES);

it('writes one sensitive_view on the task per photo opened', function () {
    Storage::fake('proofs');
    W::workPhotos($this->task, TaskPhotoKind::Proof, 2);
    $staff = AF::staff('moderator');

    AF::get($staff, "/admin/tasks/{$this->task->ulid}/photos/proof-0")->assertOk();
    AF::get($staff, "/admin/tasks/{$this->task->ulid}/photos/proof-1")->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['task'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$this->task->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$staff->id]);
});

it('answers 404 to an unknown photo name, a missing photo, a task photo of another task and an unknown task, and logs nothing (:dataset)', function (string $case) {
    Storage::fake('proofs');
    W::workPhotos($this->task, TaskPhotoKind::Proof, 1);
    W::workPhotos(W::assigned($this->poster, A::worker()), TaskPhotoKind::Before, 1);

    $uri = match ($case) {
        'unknown name' => "/admin/tasks/{$this->task->ulid}/photos/selfie-0",
        'gallery kind' => "/admin/tasks/{$this->task->ulid}/photos/task-0",
        'missing sort' => "/admin/tasks/{$this->task->ulid}/photos/proof-1",
        'other task' => "/admin/tasks/{$this->task->ulid}/photos/before-0",
        'unknown task' => '/admin/tasks/01jbf6q2m8r4t6v8x0z2b4d6f8/photos/proof-0',
    };

    AF::get(AF::staff('admin'), $uri)->assertNotFound();

    expect(AF::sensitiveViews())->toBe(0);
})->with(['unknown name', 'gallery kind', 'missing sort', 'other task', 'unknown task']);

it('refuses staff linked to the poster or the worker a task photo and logs nothing (:dataset)', function (string $party) {
    Storage::fake('proofs');
    W::workPhotos($this->task, TaskPhotoKind::Proof, 1);

    AF::assertSelfRefused(AF::get(AF::staff('owner', linked: $party === 'poster' ? $this->poster : $this->worker), "/admin/tasks/{$this->task->ulid}/photos/proof-0"));

    expect(AF::sensitiveViews())->toBe(0);
})->with(['poster', 'worker']);

it('sends staff linked to a party no proof note, applications or photos on the task page (:dataset)', function (string $party) {
    Storage::fake('proofs');
    $task = W::proofSubmitted($this->poster, A::worker(), ['proof_note' => 'Tapos na po, nilinis ang buong bakuran.']);
    A::application($task, A::worker(), ['note' => 'Kaya ko po ito bukas.']);
    W::workPhotos($task, TaskPhotoKind::Proof, 1);
    $linked = $party === 'poster' ? $this->poster : $task->worker;

    $seen = AF::props(AF::get(AF::staff('moderator'), "/admin/tasks/{$task->ulid}"));
    $response = AF::get(AF::staff('owner', linked: $linked), "/admin/tasks/{$task->ulid}");
    $own = AF::props($response);

    expect($seen['task']['proof_note'])->toBe('Tapos na po, nilinis ang buong bakuran.')
        ->and($seen['applications'])->not->toBe([])
        ->and($seen['photos'])->not->toBe([])
        ->and($own['own_account'])->toBeTrue()
        ->and($own['task']['proof_note'])->toBeNull()
        ->and($own['applications'])->toBe([])
        ->and($own['photos'])->toBe([])
        ->and(AF::propsJson($response))->not->toContain('nilinis ang buong bakuran')->not->toContain('Kaya ko po ito bukas');
})->with(['poster', 'worker']);

it('answers 429 to the 61st work photo in a minute by one staff member across the task and dispute photo routes, and not to another', function () {
    Storage::fake('proofs');
    W::workPhotos($this->task, TaskPhotoKind::Proof, 1);
    $dispute = R::disputeRow($this->task);
    $staff = AF::staff('moderator');

    foreach (range(1, 60) as $fetch) {
        $uri = $fetch % 2 === 0 ? "/admin/tasks/{$this->task->ulid}/photos/proof-0" : "/admin/disputes/{$dispute->ulid}/photos/proof-0";
        expect(AF::get($staff, $uri)->getStatusCode())->toBe(200, "fetch {$fetch}");
    }

    AF::get($staff, "/admin/tasks/{$this->task->ulid}/photos/proof-0")->assertStatus(429);
    AF::get($staff, "/admin/disputes/{$dispute->ulid}/photos/proof-0")->assertStatus(429);
    AF::get(AF::staff('moderator'), "/admin/tasks/{$this->task->ulid}/photos/proof-0")->assertOk();
});

it('sends the check-in distances to every role as their own prop, outside the pin (:dataset)', function (string $role) {
    DB::table('task_locations')->where('task_id', $this->task->id)->update(['start_distance_m' => 120, 'proof_distance_m' => 640]);

    $props = AF::props(AF::get(AF::staff($role), "/admin/tasks/{$this->task->ulid}"));

    expect($props['checkin'])->toBe(['start_distance_m' => 120, 'proof_distance_m' => 640]);

    if ($role === 'moderator') {
        expect(array_key_exists('location', $props))->toBeFalse();
    } else {
        expect($props['location'])->not->toHaveKeys(['start_distance_m', 'proof_distance_m']);
    }
})->with(AF::ROLES);
