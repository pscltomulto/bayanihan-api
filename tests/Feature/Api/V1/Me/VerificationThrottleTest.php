<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('private');
});

function submitId(User $user)
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/verification', [
        'id_type' => 'philsys',
        'id_image' => UploadedFile::fake()->image('id.jpg'),
        'selfie' => UploadedFile::fake()->image('selfie.jpg'),
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
    ], ['Accept' => 'application/json']);
}

it('allows 3 submissions per user per day and refuses the 4th', function () {
    $user = User::factory()->tier1()->create();

    submitId($user)->assertCreated();
    submitId($user)->assertStatus(409);
    submitId($user)->assertStatus(409);

    AuthFixtures::assertThrottled(submitId($user));
    submitId(User::factory()->tier1()->create())->assertCreated();

    $this->travel(1)->days();
    $this->travel(1)->minutes();
    submitId($user)->assertStatus(409);
});
