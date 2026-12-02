<?php

use App\Enums\Language;
use App\Enums\UserStatus;
use App\Models\Category;
use App\Models\User;
use App\Services\Admin\ReferenceDataService;
use Database\Seeders\CategorySeeder;
use Tests\Support\AdminFixtures;
use Tests\Support\AuthFixtures;

/*
| Run I1b task 1: GET /api/v1/categories.
|
| Contract:
| - Signed-in only (Q1): guest 401, closed 403 ACCOUNT_CLOSED, suspended 200.
| - The whole active list, each item exactly {key, label, icon}, label in the
|   user's language (Q10), ordered by sort then key.
| - Same caching as barangays; the ETag differs between en and fil users and
|   after an admin edit.
*/

beforeEach(function () {
    AuthFixtures::boot();
    (new CategorySeeder)->run();
});

function listCategories(User $user, array $headers = [])
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->getJson('/api/v1/categories', $headers);
}

it('refuses a guest with 401 UNAUTHENTICATED', function () {
    assertErrorShape($this->getJson('/api/v1/categories'), 401, 'UNAUTHENTICATED');
});

it('refuses a closed account with 403 ACCOUNT_CLOSED', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $user->forceFill(['status' => UserStatus::Closed])->save();

    assertErrorShape($this->withToken($token)->getJson('/api/v1/categories'), 403, 'ACCOUNT_CLOSED');
});

it('lets a suspended user read the list', function () {
    listCategories(User::factory()->create(['status' => UserStatus::Suspended]))->assertOk();
});

it('returns the nine seeded categories as exactly key, label and icon, in Filipino for a fil user', function () {
    $response = listCategories(User::factory()->create(['language' => Language::Fil]))->assertOk();

    expect(array_keys($response->json()))->toBe(['data'])
        ->and($response->json('data'))->toBe([
            ['key' => 'house_cleaning', 'label' => 'Paglilinis ng bahay', 'icon' => 'cleaning_services'],
            ['key' => 'laundry', 'label' => 'Paglalaba', 'icon' => 'local_laundry_service'],
            ['key' => 'gardening', 'label' => 'Paghahalaman', 'icon' => 'yard'],
            ['key' => 'car_wash', 'label' => 'Paghuhugas ng sasakyan', 'icon' => 'local_car_wash'],
            ['key' => 'plumbing', 'label' => 'Pagtutubero', 'icon' => 'plumbing'],
            ['key' => 'repairs', 'label' => 'Pagkukumpuni', 'icon' => 'handyman'],
            ['key' => 'errands_delivery', 'label' => 'Utos at padala', 'icon' => 'delivery_dining'],
            ['key' => 'tutoring', 'label' => 'Pagtuturo', 'icon' => 'school'],
            ['key' => 'others', 'label' => 'Iba pa', 'icon' => 'more_horiz'],
        ]);
});

it('labels in English for an en user', function () {
    $labels = array_column(listCategories(User::factory()->create(['language' => Language::En]))->json('data'), 'label', 'key');

    expect($labels['house_cleaning'])->toBe('House cleaning')
        ->and($labels['errands_delivery'])->toBe('Errands & delivery');
});

it('switches the labels after the user changes language', function () {
    $user = User::factory()->create(['language' => Language::Fil]);

    expect(listCategories($user)->json('data.1.label'))->toBe('Paglalaba');

    $this->withToken(AuthFixtures::token($user))->patchJson('/api/v1/me', ['language' => 'en'])->assertOk();

    expect(listCategories($user->refresh())->json('data.1.label'))->toBe('Laundry');
});

it('orders by sort, then by key', function () {
    Category::factory()->create(['key' => 'zz_first', 'sort' => 1]);
    Category::factory()->create(['key' => 'aa_second', 'sort' => 5]);
    Category::factory()->create(['key' => 'bb_third', 'sort' => 5]);

    $keys = array_column(listCategories(User::factory()->create())->json('data'), 'key');

    expect(array_slice($keys, 0, 3))->toBe(['zz_first', 'aa_second', 'bb_third']);
});

it('leaves out a category deactivated through the console', function () {
    $staff = AdminFixtures::staff('owner');
    app(ReferenceDataService::class)->updateCategory($staff, Category::query()->where('key', 'tutoring')->firstOrFail(), ['active' => false], 'Not offered');

    $keys = array_column(listCategories(User::factory()->create())->json('data'), 'key');

    expect($keys)->not->toContain('tutoring')->toHaveCount(8);
});

it('sends private no-cache and a weak ETag, and answers 304 to a matching If-None-Match', function () {
    $user = User::factory()->create();
    $first = listCategories($user)->assertOk();
    $etag = (string) $first->headers->get('ETag');

    expect($etag)->toStartWith('W/"')
        ->and((string) $first->headers->get('Cache-Control'))->toContain('private')->toContain('no-cache');

    $second = listCategories($user, ['If-None-Match' => $etag]);

    $second->assertStatus(304);
    expect($second->getContent())->toBe('');
});

it('gives en and fil users different ETags', function () {
    $fil = listCategories(User::factory()->create(['language' => Language::Fil]))->headers->get('ETag');
    $en = listCategories(User::factory()->create(['language' => Language::En]))->headers->get('ETag');

    expect($fil)->not->toBe($en);

    listCategories(User::factory()->create(['language' => Language::En]), ['If-None-Match' => (string) $fil])->assertOk();
});

it('changes the ETag after an admin edit', function () {
    $user = User::factory()->create(['language' => Language::En]);
    $before = (string) listCategories($user)->headers->get('ETag');

    app(ReferenceDataService::class)->updateCategory(AdminFixtures::staff('owner'), Category::query()->where('key', 'laundry')->firstOrFail(), ['label_en' => 'Laundry and ironing'], 'Clearer label');

    $after = listCategories($user, ['If-None-Match' => $before])->assertOk();

    expect($after->headers->get('ETag'))->not->toBe($before)
        ->and($after->json('data.1.label'))->toBe('Laundry and ironing');
});
