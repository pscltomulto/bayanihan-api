<?php

/*
| Doc checks for plan task 19 (Q26 "edit directly", and the owner's
| 2026-11-03 launch city correction). Decision records keep their history and
| are not checked.
*/

function phase6Doc(string $path): string
{
    return (string) file_get_contents(base_path($path));
}

it('names Dumaguete, not Bongao or Tawi-Tawi, in the spec and the build plan (:dataset)', function (string $path) {
    expect(phase6Doc($path))->not->toContain('Bongao')
        ->not->toContain('Tawi-Tawi')
        ->toContain('Dumaguete');
})->with(['docs/spec.md', 'docs/BUILD_PLAN.md']);

it('no longer says the proof is always 1 to 4 photos', function () {
    $spec = phase6Doc('docs/spec.md');

    expect($spec)->not->toContain('Worker submits proof: 1–4 photos')
        ->not->toContain('| Photo proof | Required before the poster can confirm |')
        ->toContain('proof_photos_required');
    expect(phase6Doc('docs/BUILD_PLAN.md'))->not->toContain('`POST /tasks/{ulid}/proof` (1–4 photos,');
});

it('documents the Phase 6 columns, the before photo kind, the chat pairing and new_sign_in in database.md', function () {
    $database = phase6Doc('docs/database.md');

    expect($database)->toContain('proof_photos_required')
        ->toContain('pick_reminded_at')
        ->toContain('deadline_reminded_at')
        ->toContain('auto_release_warned_at')
        ->toContain('`before`')
        ->toContain('notifications_notifiable_created_index')
        ->toContain('notifications_notifiable_read_index')
        ->toContain('`new_sign_in`')
        ->toContain('max_proof_photos')
        ->toContain('deadline_reminder_hours')
        ->toContain('auto_release_warning_hours')
        ->not->toContain('`proof` (1–4)')
        ->not->toContain('| `type` | VARCHAR(255) | | Notification class |');
    expect($database)->toMatch('/### `chat_messages`.*?`ulid`.*?`worker_id`/s');
});

it('records the Phase 6 decisions in decision 0006', function () {
    $decision = phase6Doc('docs/decisions/0006-phase-6-work-chat-notifications.md');

    expect($decision)->toContain('proof_photos_required')
        ->toContain('user_stats')
        ->toContain('FCM')
        ->toContain('chat_lock_days');
});
