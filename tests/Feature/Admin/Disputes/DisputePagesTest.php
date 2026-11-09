<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Services\FeeCalculator;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 6: Admin/Disputes/Index (prop disputes, sorted by
| decision_due_at, oldest due first; ?status=awaiting|open|resolved, default
| every unresolved one; each item {ulid, status, decision_due_at, overdue,
| task_title}) and Admin/Disputes/Show (props dispute — with
| statement_poster, statement_worker, evidence [{ulid, side, url}] —, task,
| can_resolve, own_account). Opening Show writes one sensitive_view log;
| evidence photos stream from /admin/disputes/{ulid}/photos/{evidenceUlid}.
*/

beforeEach(function () {
    R::boot();
    [$this->poster, $this->worker] = R::pair();
    $this->task = T::assignedTask($this->poster, $this->worker, TaskStatus::ProofSubmitted);
    $this->task->forceFill(['title' => R::TITLE])->save();
    A::application($this->task, $this->worker, ['status' => ApplicationStatus::Accepted]);
    $this->dispute = R::disputeRow($this->task, ['status' => 'open', 'statement_worker' => 'Natapos ko po ang lahat ng hiniling.', 'decision_due_at' => now()->addHours(30)]);
});

it('lists unresolved disputes, the one due first on top, and marks overdue ones', function () {
    $due = R::disputeRow(T::assignedTask($this->poster, A::worker()), ['decision_due_at' => now()->subHour()]);
    R::resolvedDispute(T::assignedTask($this->poster, A::worker(), TaskStatus::Completed));

    $response = AF::get(AF::staff('moderator'), '/admin/disputes');

    AF::assertPage($response, 'Admin/Disputes/Index');
    $items = AF::listOf(AF::props($response), 'disputes');
    expect(array_column($items, 'ulid'))->toBe([$due->ulid, $this->dispute->ulid])
        ->and(array_column($items, 'overdue'))->toBe([true, false])
        ->and($items[1]['task_title'])->toBe(R::TITLE);
});

it('lists and opens a dispute whose task was deleted', function () {
    $this->task->delete();
    $staff = AF::staff('admin');

    $items = AF::listOf(AF::props(AF::get($staff, '/admin/disputes')), 'disputes');
    expect(array_column($items, 'task_title'))->toBe([R::TITLE]);

    AF::assertPage(AF::get($staff, "/admin/disputes/{$this->dispute->ulid}"), 'Admin/Disputes/Show');
});

it('filters by status (:dataset)', function (string $status, string $expected) {
    $awaiting = R::disputeRow(T::assignedTask($this->poster, A::worker()));
    $resolved = R::resolvedDispute(T::assignedTask($this->poster, A::worker(), TaskStatus::Completed));
    $ulids = ['awaiting' => $awaiting->ulid, 'open' => $this->dispute->ulid, 'resolved' => $resolved->ulid];

    $items = AF::listOf(AF::props(AF::get(AF::staff('admin'), "/admin/disputes?status={$status}")), 'disputes');

    expect(array_column($items, 'ulid'))->toBe([$ulids[$expected]]);
})->with([['awaiting', 'awaiting'], ['open', 'open'], ['resolved', 'resolved']]);

it('shows both statements and the evidence photos with console links', function () {
    Storage::fake('proofs');
    [$evidence] = R::evidenceRows($this->dispute, $this->poster, 1);

    $response = AF::get(AF::staff('admin'), "/admin/disputes/{$this->dispute->ulid}");

    AF::assertPage($response, 'Admin/Disputes/Show');
    $props = AF::props($response);
    expect($props['dispute']['statement_poster'])->toBe(R::STATEMENT)
        ->and($props['dispute']['statement_worker'])->toBe('Natapos ko po ang lahat ng hiniling.')
        ->and($props['dispute']['evidence'][0]['url'])->toBe("/admin/disputes/{$this->dispute->ulid}/photos/{$evidence->ulid}")
        ->and($props['dispute']['evidence'][0]['side'])->toBe('poster')
        ->and(AF::propsJson($response))->not->toContain($evidence->path);
});

it('lets owner and admin rule and shows a moderator the page without the ruling (:dataset)', function (string $role, bool $canResolve) {
    $props = AF::props(AF::get(AF::staff($role), "/admin/disputes/{$this->dispute->ulid}"));

    expect($props['can_resolve'])->toBe($canResolve)
        ->and($props['own_account'])->toBeFalse();
})->with([['owner', true], ['admin', true], ['moderator', false]]);

it('greys out the ruling for staff linked to a party', function () {
    $props = AF::props(AF::get(AF::staff('admin', linked: $this->worker), "/admin/disputes/{$this->dispute->ulid}"));

    expect($props['own_account'])->toBeTrue()
        ->and($props['can_resolve'])->toBeFalse();
});

it('shows staff linked to a party the page without statements, evidence, work photos or chat, and logs no view', function () {
    Storage::fake('proofs');
    R::evidenceRows($this->dispute, $this->poster, 1);
    W::workPhotos($this->task, TaskPhotoKind::Proof, 1);
    W::chat($this->task, $this->poster, 'Pakiayos po ang upuan sa likod.');

    $response = AF::get(AF::staff('admin', linked: $this->worker), "/admin/disputes/{$this->dispute->ulid}");

    AF::assertPage($response, 'Admin/Disputes/Show');
    $props = AF::props($response);
    expect($props['own_account'])->toBeTrue()
        ->and($props['dispute']['statement_poster'])->toBeNull()
        ->and($props['dispute']['statement_worker'])->toBeNull()
        ->and($props['dispute']['evidence'])->toBe([])
        ->and($props['task']['photos'])->toBe([])
        ->and($props['chat'])->toBeNull()
        ->and(AF::propsJson($response))->not->toContain(R::STATEMENT)
        ->not->toContain('Natapos ko po ang lahat ng hiniling.')
        ->not->toContain('Pakiayos po ang upuan sa likod.')
        ->not->toContain('/photos/')
        ->and(AF::sensitiveViews())->toBe(0);
});

it('refuses staff linked to a party every dispute photo and logs no view (:dataset)', function (string $kind) {
    Storage::fake('proofs');
    [$evidence] = R::evidenceRows($this->dispute, $this->poster, 1);
    W::workPhotos($this->task, TaskPhotoKind::Proof, 1);
    $photo = $kind === 'evidence' ? $evidence->ulid : 'proof-0';

    AF::assertSelfRefused(AF::get(AF::staff('moderator', linked: $this->poster), "/admin/disputes/{$this->dispute->ulid}/photos/{$photo}"));

    expect(AF::sensitiveViews())->toBe(0);
})->with(['evidence', 'work photo']);

it('writes one sensitive_view log per opening of the dispute page', function () {
    $staff = AF::staff('moderator');

    AF::get($staff, "/admin/disputes/{$this->dispute->ulid}")->assertOk();
    AF::get($staff, "/admin/disputes/{$this->dispute->ulid}")->assertOk();

    expect(AF::sensitiveViews($this->dispute))->toBe(2)
        ->and(AF::logs()->count())->toBe(2);
});

it('streams an evidence photo to staff, never cached', function () {
    Storage::fake('proofs');
    [$evidence] = R::evidenceRows($this->dispute, $this->worker, 1);

    $response = AF::get(AF::staff('moderator'), "/admin/disputes/{$this->dispute->ulid}/photos/{$evidence->ulid}");

    $response->assertOk();
    expect($response->streamedContent() ?: $response->getContent())->toBe(Storage::disk('proofs')->get($evidence->path))
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('writes one sensitive_view on the dispute per photo opened', function () {
    Storage::fake('proofs');
    [$evidence] = R::evidenceRows($this->dispute, $this->worker, 1);
    W::workPhotos($this->task, TaskPhotoKind::Proof, 1);
    $staff = AF::staff('moderator');

    AF::get($staff, "/admin/disputes/{$this->dispute->ulid}/photos/{$evidence->ulid}")->assertOk();
    AF::get($staff, "/admin/disputes/{$this->dispute->ulid}/photos/proof-0")->assertOk();

    $logs = AF::logs('sensitive_view');
    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('subject_type')->unique()->all())->toBe(['dispute'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$this->dispute->id])
        ->and($logs->pluck('admin_user_id')->unique()->all())->toBe([$staff->id]);
});

it('streams the task\'s start and proof photos through the dispute, never cached, and 404s a missing one (:dataset)', function (TaskPhotoKind $kind, string $name) {
    Storage::fake('proofs');
    $second = W::workPhotos($this->task, $kind, 2)[1];
    W::workPhotos(T::assignedTask($this->poster, A::worker()), $kind, 3);

    $response = AF::get(AF::staff('admin'), "/admin/disputes/{$this->dispute->ulid}/photos/{$name}-1");

    $response->assertOk();
    expect($response->streamedContent() ?: $response->getContent())->toBe(Storage::disk('proofs')->get($second->path))
        ->and($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    AF::get(AF::staff('admin'), "/admin/disputes/{$this->dispute->ulid}/photos/{$name}-2")->assertNotFound();
})->with([[TaskPhotoKind::Before, 'before'], [TaskPhotoKind::Proof, 'proof']]);

it('answers 404 for a photo of another dispute', function () {
    Storage::fake('proofs');
    $other = R::disputeRow(T::assignedTask($this->poster, A::worker()));
    [$evidence] = R::evidenceRows($other, $this->poster, 1);

    AF::get(AF::staff('admin'), "/admin/disputes/{$this->dispute->ulid}/photos/{$evidence->ulid}")->assertNotFound();
});

it('answers 404 for an unknown dispute', function () {
    AF::get(AF::staff('admin'), '/admin/disputes/01JBF6Q2M8R4T6V8X0Z2B4D6F8')->assertNotFound();
});

// --- chat on the dispute page --------------------------------------------------------

it('shows the pairing\'s chat on the dispute page with each line\'s side', function () {
    W::chat($this->task, $this->poster, 'Nasaan ka na po?');
    W::chat($this->task, $this->worker, 'Papunta na po.', ['flagged' => true]);
    W::chat($this->task, null, 'Nagsimula na ang trabaho.');
    W::chat($this->task, $this->worker, null, ['type' => 'image', 'image_path' => 'chat/x.jpg']);

    $chat = AF::props(AF::get(AF::staff('moderator'), "/admin/disputes/{$this->dispute->ulid}"))['chat'];

    expect(array_column($chat, 'side'))->toBe(['poster', 'worker', 'system', 'worker'])
        ->and(array_column($chat, 'flagged'))->toBe([false, true, false, false])
        ->and(array_column($chat, 'image'))->toBe([false, false, false, true])
        ->and($chat[3]['body'])->toBeNull()
        ->and(AF::propsJson(AF::get(AF::staff('moderator'), "/admin/disputes/{$this->dispute->ulid}")))->not->toContain('chat/x.jpg');
});

it('uses the console chat window on the dispute page: 30 days after a ruling, longer while a report is open', function () {
    W::chat($this->task, $this->poster, 'Salamat po!');
    $this->dispute->forceFill(['status' => 'resolved', 'outcome' => 'release_worker'])->save();
    $staff = AF::staff('admin');
    $chat = fn () => AF::props(AF::get($staff, "/admin/disputes/{$this->dispute->ulid}"))['chat'];

    $this->dispute->forceFill(['resolved_at' => now()->subDays(29)])->save();
    expect($chat())->toHaveCount(1);

    $this->dispute->forceFill(['resolved_at' => now()->subDays(31)])->save();
    expect($chat())->toBeNull();

    R::reportRow(T::poster(0, 2), 'task', $this->task->id, $this->poster->id);
    expect($chat())->toHaveCount(1);
});

// --- split preview ---------------------------------------------------------------------

it('sends a ruling staff member the fee for every possible worker share, as FeeCalculator computes it', function () {
    $fees = app(FeeCalculator::class);
    $points = $this->task->fresh()->points;

    $splitFees = AF::props(AF::get(AF::staff('admin'), "/admin/disputes/{$this->dispute->ulid}"))['split_fees'];

    expect($splitFees)->toHaveCount($points - 1)
        ->and($splitFees)->toBe(array_map(fn (int $share) => $fees->splitFee($share), range(1, $points - 1)));
});

it('sends no split fees to staff who cannot rule (:dataset)', function (string $case) {
    $staff = $case === 'moderator' ? AF::staff('moderator') : AF::staff('admin', linked: $this->worker);

    expect(AF::props(AF::get($staff, "/admin/disputes/{$this->dispute->ulid}"))['split_fees'])->toBeNull();
})->with(['moderator', 'linked to a party']);
