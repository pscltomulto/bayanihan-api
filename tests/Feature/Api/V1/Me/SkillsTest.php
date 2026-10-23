<?php

use App\Enums\Language;
use App\Enums\UserStatus;
use App\Models\Category;
use App\Models\User;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
});

function putSkills(User $user, mixed $categories)
{
    return test()->withToken(AuthFixtures::token($user))->putJson('/api/v1/me/skills', ['categories' => $categories]);
}

it('sets the skills and returns them as key and label', function () {
    Category::factory()->create(['key' => 'laundry', 'label_en' => 'Laundry', 'label_fil' => 'Paglalaba', 'sort' => 1]);
    Category::factory()->create(['key' => 'errands', 'label_en' => 'Errands', 'label_fil' => 'Utos', 'sort' => 2]);
    $user = User::factory()->create(['language' => Language::En]);

    $response = putSkills($user, ['laundry', 'errands'])->assertOk();

    expect($response->json('data'))->toEqualCanonicalizing([
        ['key' => 'laundry', 'label' => 'Laundry'],
        ['key' => 'errands', 'label' => 'Errands'],
    ])->and($user->skills()->pluck('key')->all())->toEqualCanonicalizing(['laundry', 'errands']);
});

it('labels the skills in the user language', function () {
    Category::factory()->create(['key' => 'laundry', 'label_en' => 'Laundry', 'label_fil' => 'Paglalaba']);
    $user = User::factory()->create(['language' => Language::Fil]);

    putSkills($user, ['laundry'])->assertOk()->assertExactJson(['data' => [['key' => 'laundry', 'label' => 'Paglalaba']]]);
});

it('replaces the previous skills', function () {
    $old = Category::factory()->create(['key' => 'painting']);
    Category::factory()->create(['key' => 'laundry']);
    $user = User::factory()->create();
    $user->skills()->attach($old);

    putSkills($user, ['laundry'])->assertOk();

    expect($user->skills()->pluck('key')->all())->toBe(['laundry']);
});

it('clears the skills with an empty list', function () {
    $user = User::factory()->create();
    $user->skills()->attach(Category::factory()->create());

    putSkills($user, [])->assertOk()->assertExactJson(['data' => []]);

    expect($user->skills()->count())->toBe(0);
});

it('accepts 5 skills and refuses 6', function () {
    $keys = Category::factory()->count(6)->create()->pluck('key')->all();
    $user = User::factory()->create();

    putSkills($user, array_slice($keys, 0, 5))->assertOk();
    AuthFixtures::assertValidationError(putSkills($user, $keys), 'categories');

    expect($user->skills()->count())->toBe(5);
});

it('rejects an unknown category key', function () {
    Category::factory()->create(['key' => 'laundry']);

    AuthFixtures::assertValidationError(putSkills(User::factory()->create(), ['laundry', 'space_travel']), 'categories');
});

it('rejects an inactive category', function () {
    Category::factory()->create(['key' => 'retired', 'active' => false]);

    AuthFixtures::assertValidationError(putSkills(User::factory()->create(), ['retired']), 'categories');
});

it('rejects duplicate keys', function () {
    Category::factory()->create(['key' => 'laundry']);

    AuthFixtures::assertValidationError(putSkills(User::factory()->create(), ['laundry', 'laundry']), 'categories');
});

it('requires categories to be a list', function (mixed $value) {
    AuthFixtures::assertValidationError(putSkills(User::factory()->create(), $value), 'categories');
})->with([
    'missing' => null,
    'string' => 'laundry',
]);

it('leaves skills unchanged when the request is invalid', function () {
    $keep = Category::factory()->create(['key' => 'laundry']);
    $user = User::factory()->create();
    $user->skills()->attach($keep);

    putSkills($user, ['space_travel'])->assertStatus(422);

    expect($user->skills()->pluck('key')->all())->toBe(['laundry']);
});

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED', function () {
    Category::factory()->create(['key' => 'laundry']);
    $user = User::factory()->create(['status' => UserStatus::Suspended]);

    assertErrorShape(putSkills($user, ['laundry']), 403, 'ACCOUNT_SUSPENDED');
    expect($user->skills()->count())->toBe(0);
});
