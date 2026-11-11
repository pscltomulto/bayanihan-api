<?php

use App\Http\Requests\Admin\BarangayRequest;
use App\Models\AdminUser;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\ModerationWord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Plan task 15, Q5, Q22: moderation words (ability moderation_words.edit:
| every role), categories and barangays (ability reference_data.edit: owner
| and admin; a moderator gets the 403 Admin/Error page).
|
| Contract assumed (every write takes a reason, stored on its log):
|   GET    /admin/moderation-words           Admin/ModerationWords/Index, props.words [{id, word, language, action}]
|   POST   /admin/moderation-words           {word ≤ 80, language en|fil|ceb, action block|review}
|   PUT    /admin/moderation-words/{id}      {action}
|   DELETE /admin/moderation-words/{id}
|          (words have no ulid; the numeric id travels only in staff forms, like verification_id in 8a)
|   GET    /admin/categories                 Admin/Categories/Index, props.categories
|   POST   /admin/categories                 {key snake_case ≤ 32, label_en, label_fil ≤ 40, icon ≤ 40, sort, active}
|   PUT    /admin/categories/{key}           any of {label_en, label_fil, icon, sort, active}
|   GET    /admin/barangays                  Admin/Barangays/Index, props.barangays
|   POST   /admin/barangays                  {key, name ≤ 60, lat, lng, radius_m ≥ 1, active}; municipality dumaguete
|   PUT    /admin/barangays/{key}            any of {name, lat, lng, radius_m, active}
|   No DELETE route for categories or barangays (deactivate instead).
| Logs: moderation_word_change (on the word), category_change (on the
| category), barangay_change (on the barangay); before/after hold the
| changed fields. A duplicate (word, language) or key is a validation error.
| The word list never leaves through /api/v1.
*/

beforeEach(function () {
    R::boot();
    $this->admin = AF::staff('admin');
    $this->poster = T::poster(5000);
});

const REF_WORD = 'pekengpera';

function refSend(?AdminUser $staff, string $method, string $uri, array $body, string $from): TestResponse
{
    return AF::send($staff, $method, $uri, $body + ['reason' => 'Pilot moderation review'], $from);
}

function refWord(?AdminUser $staff, string $method, string $uri = '/admin/moderation-words', array $body = []): TestResponse
{
    return refSend($staff, $method, $uri, $body, '/admin/moderation-words');
}

function refPostTask(array $overrides = []): TestResponse
{
    return T::post(test()->poster, T::payload($overrides));
}

function refState(): array
{
    return AF::stateWith('moderation_words', 'categories', 'barangays');
}

// --- moderation words -----------------------------------------------------------------

it('blocks the next post as soon as staff add a block word, and stops when they delete it', function () {
    refPostTask(['title' => 'Bili ng '.REF_WORD.' sa Daro'])->assertCreated();

    AF::assertFlashSuccess(refWord(AF::staff('moderator'), 'POST', body: ['word' => REF_WORD, 'language' => 'fil', 'action' => 'block']));

    $blocked = refPostTask(['title' => 'Bili ng '.REF_WORD.' ulit']);
    assertErrorShape($blocked, 422, 'CONTENT_BLOCKED');
    expect($blocked->getContent())->not->toContain(REF_WORD);

    $word = ModerationWord::query()->where('word', REF_WORD)->sole();
    AF::assertFlashSuccess(refWord($this->admin, 'DELETE', "/admin/moderation-words/{$word->id}"));

    expect(ModerationWord::query()->where('word', REF_WORD)->exists())->toBeFalse();
    refPostTask(['title' => 'Bili ng '.REF_WORD.' muli'])->assertCreated();
});

it('holds a post for review on a review word and blocks it once staff change the word to block', function () {
    $word = ModerationWord::factory()->create(['word' => REF_WORD, 'language' => 'fil', 'action' => 'review']);
    expect(refPostTask(['title' => 'Bili ng '.REF_WORD])->assertCreated()->json('data.moderation'))->toBe('held');

    AF::assertFlashSuccess(refWord($this->admin, 'PUT', "/admin/moderation-words/{$word->id}", ['action' => 'block']));

    assertErrorShape(refPostTask(['title' => 'Bili ng '.REF_WORD.' ulit']), 422, 'CONTENT_BLOCKED');
    AF::assertLogged($this->admin, 'moderation_word_change', $word, ['action' => 'review'], ['action' => 'block']);
});

it('logs the added word once, as the role at the time (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    AF::assertFlashSuccess(refWord($staff, 'POST', body: ['word' => REF_WORD, 'language' => 'ceb', 'action' => 'review']));

    $word = ModerationWord::query()->where('word', REF_WORD)->sole();
    expect($word->language->value)->toBe('ceb')
        ->and($word->action->value)->toBe('review');
    AF::assertLogged($staff, 'moderation_word_change', $word, null, ['action' => 'review']);
})->with(AF::ROLES);

it('logs a deleted word with its id', function () {
    $word = ModerationWord::factory()->create(['word' => REF_WORD, 'language' => 'en', 'action' => 'block']);

    AF::assertFlashSuccess(refWord($this->admin, 'DELETE', "/admin/moderation-words/{$word->id}"));

    AF::assertLogged($this->admin, 'moderation_word_change', $word, ['action' => 'block']);
});

it('refuses the same word twice in one language, and allows it in another', function () {
    ModerationWord::factory()->create(['word' => REF_WORD, 'language' => 'fil', 'action' => 'block']);
    $before = refState();

    refWord($this->admin, 'POST', body: ['word' => REF_WORD, 'language' => 'fil', 'action' => 'review'])->assertSessionHasErrors('word');
    expect(refState())->toBe($before);

    AF::assertFlashSuccess(refWord($this->admin, 'POST', body: ['word' => REF_WORD, 'language' => 'ceb', 'action' => 'review']));
    expect(ModerationWord::query()->where('word', REF_WORD)->count())->toBe(2);
});

it('validates a new word (:dataset)', function (array $body, string $field) {
    $before = refState();

    refWord($this->admin, 'POST', body: $body + ['word' => REF_WORD, 'language' => 'fil', 'action' => 'block'])->assertSessionHasErrors($field);

    expect(refState())->toBe($before);
})->with([
    'no word' => [['word' => ''], 'word'],
    'word over 80' => [['word' => str_repeat('w', 81)], 'word'],
    'unknown language' => [['language' => 'tl'], 'language'],
    'unknown action' => [['action' => 'hide'], 'action'],
]);

it('keeps a Unicode word as entered, lists it, and filters with it', function () {
    AF::assertFlashSuccess(refWord($this->admin, 'POST', body: ['word' => 'kañonggolpe', 'language' => 'ceb', 'action' => 'block']));

    expect(DB::table('moderation_words')->where('language', 'ceb')->value('word'))->toBe('kañonggolpe');
    $page = AF::get($this->admin, '/admin/moderation-words');
    AF::assertPage($page, 'Admin/ModerationWords/Index');
    expect(collect(AF::listOf(AF::props($page), 'words'))->pluck('word')->all())->toContain('kañonggolpe');
    assertErrorShape(refPostTask(['description' => 'May kañonggolpe dito sa kanto.']), 422, 'CONTENT_BLOCKED');
});

it('never exposes the word list through the app API', function () {
    $api = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => str_starts_with($uri, 'api/'));

    expect($api->filter(fn ($uri) => str_contains($uri, 'moderation') || str_contains($uri, 'word'))->values()->all())->toBe([])
        ->and(collect(Route::getRoutes()->getRoutes())->contains(fn ($r) => $r->uri() === 'admin/moderation-words'))->toBeTrue();
});

// --- categories -------------------------------------------------------------------------

it('creates a category that new tasks can use at once, logged on the category', function () {
    AF::assertFlashSuccess(refSend($this->admin, 'POST', '/admin/categories', [
        'key' => 'laundry', 'label_en' => 'Laundry', 'label_fil' => 'Labada', 'icon' => 'local_laundry_service', 'sort' => 7, 'active' => true,
    ], '/admin/categories'));

    $category = Category::query()->where('key', 'laundry')->sole();
    expect([$category->label_en, $category->label_fil, $category->icon, $category->sort, $category->active])->toBe(['Laundry', 'Labada', 'local_laundry_service', 7, true])
        ->and(refPostTask(['category' => 'laundry'])->assertCreated()->json('data.category.key'))->toBe('laundry');
    AF::assertLogged($this->admin, 'category_change', $category);
});

it('deactivates a category: new tasks are refused, existing ones keep it', function () {
    $existing = T::task($this->poster);
    $owner = AF::staff('owner');

    AF::assertFlashSuccess(refSend($owner, 'PUT', '/admin/categories/car_wash', ['active' => false], '/admin/categories'));

    refPostTask()->assertStatus(422)->assertJsonValidationErrors('category');
    expect($existing->fresh()->category_id)->toBe(T::category()->id)
        ->and(T::get($this->poster, "/api/v1/tasks/{$existing->ulid}")->assertOk()->json('data.category.key'))->toBe('car_wash');
    AF::assertLogged($owner, 'category_change', T::category(), ['active' => true], ['active' => false]);
});

it('edits labels, icon and sort, logging only the changed fields', function () {
    AF::assertFlashSuccess(refSend($this->admin, 'PUT', '/admin/categories/car_wash', ['label_fil' => 'Paghugas ng kotse', 'sort' => 3], '/admin/categories'));

    $category = T::category()->fresh();
    expect($category->label_fil)->toBe('Paghugas ng kotse')
        ->and($category->sort)->toBe(3)
        ->and($category->label_en)->toBe('Car wash');
    $log = AF::assertLogged($this->admin, 'category_change', $category, null, ['label_fil' => 'Paghugas ng kotse', 'sort' => 3]);
    expect(array_keys($log->after))->toEqualCanonicalizing(['label_fil', 'sort']);
});

it('refuses a duplicate or malformed category key (:dataset)', function (string $key) {
    $before = refState();

    refSend($this->admin, 'POST', '/admin/categories', [
        'key' => $key, 'label_en' => 'Laundry', 'label_fil' => 'Labada', 'icon' => 'local_laundry_service', 'sort' => 7, 'active' => true,
    ], '/admin/categories')->assertSessionHasErrors('key');

    expect(refState())->toBe($before);
})->with(['duplicate' => 'car_wash', 'spaces and capitals' => 'Car Wash', 'over 32' => str_repeat('k', 33)]);

// --- barangays --------------------------------------------------------------------------

it('creates a barangay in Dumaguete and rebuilds the service area, so a pin there is accepted at once', function () {
    refPostTask()->assertCreated();
    $far = ['lat' => 10.2, 'lng' => 123.9];
    assertErrorShape(refPostTask($far), 422, 'OUTSIDE_SERVICE_AREA');

    AF::assertFlashSuccess(refSend($this->admin, 'POST', '/admin/barangays', ['key' => 'bantayan', 'name' => 'Bantayan', 'lat' => 10.2, 'lng' => 123.9, 'radius_m' => 900, 'active' => true], '/admin/barangays'));

    $barangay = Barangay::query()->where('key', 'bantayan')->sole();
    expect($barangay->municipality)->toBe('dumaguete')
        ->and($barangay->radius_m)->toBe(900)
        ->and($barangay->active)->toBeTrue()
        ->and($barangay->center->latitude)->toEqualWithDelta(10.2, 0.000001)
        ->and($barangay->center->longitude)->toEqualWithDelta(123.9, 0.000001)
        ->and(refPostTask($far)->assertCreated()->json('data.barangay.key'))->toBe('bantayan');
    AF::assertLogged($this->admin, 'barangay_change', $barangay);
});

it('deactivates a barangay so new tasks there are refused', function () {
    refPostTask()->assertCreated();

    AF::assertFlashSuccess(refSend($this->admin, 'PUT', '/admin/barangays/daro', ['active' => false], '/admin/barangays'));

    assertErrorShape(refPostTask(), 422, 'OUTSIDE_SERVICE_AREA');
    AF::assertLogged($this->admin, 'barangay_change', T::barangay(), ['active' => true], ['active' => false]);
});

it('edits a barangay\'s name, centre and radius', function () {
    AF::assertFlashSuccess(refSend($this->admin, 'PUT', '/admin/barangays/daro', ['name' => 'Daro (Poblacion)', 'lat' => 9.3070, 'lng' => 123.3060, 'radius_m' => 1000], '/admin/barangays'));

    $barangay = T::barangay()->fresh();
    expect($barangay->name)->toBe('Daro (Poblacion)')
        ->and($barangay->radius_m)->toBe(1000)
        ->and($barangay->center->latitude)->toEqualWithDelta(9.3070, 0.000001)
        ->and($barangay->center->longitude)->toEqualWithDelta(123.3060, 0.000001);
});

it('validates a barangay (:dataset)', function (array $body, string $field) {
    $before = refState();

    refSend($this->admin, 'POST', '/admin/barangays', $body + ['key' => 'bantayan', 'name' => 'Bantayan', 'lat' => 9.31, 'lng' => 123.30, 'radius_m' => 900, 'active' => true], '/admin/barangays')->assertSessionHasErrors($field);

    expect(refState())->toBe($before);
})->with([
    'duplicate key' => [['key' => 'daro'], 'key'],
    'latitude over 90' => [['lat' => 91], 'lat'],
    'longitude over 180' => [['lng' => 181], 'lng'],
    'radius 0' => [['radius_m' => 0], 'radius_m'],
    'no name' => [['name' => ''], 'name'],
]);

it('refuses a barangay centre outside the Negros Oriental envelope, on create and on edit (:dataset)', function (array $centre, string $field) {
    $before = refState();

    refSend($this->admin, 'POST', '/admin/barangays', $centre + ['key' => 'bantayan', 'name' => 'Bantayan', 'lat' => 9.31, 'lng' => 123.30, 'radius_m' => 900, 'active' => true], '/admin/barangays')->assertSessionHasErrors($field);
    refSend($this->admin, 'PUT', '/admin/barangays/daro', $centre + ['lat' => 9.31, 'lng' => 123.30], '/admin/barangays')->assertSessionHasErrors($field);

    expect(refState())->toBe($before);
})->with([
    'Manila latitude' => [['lat' => 14.6], 'lat'],
    'south of Mindanao coast' => [['lat' => 8.0], 'lat'],
    'Iloilo longitude' => [['lng' => 122.0], 'lng'],
    'east of Cebu' => [['lng' => 124.5], 'lng'],
    'null island' => [['lat' => 0, 'lng' => 0], 'lat'],
]);

it('keeps every seeded barangay centre inside the envelope a staff edit is held to', function () {
    $barangays = Barangay::query()->get();

    expect($barangays)->not->toBeEmpty();
    foreach ($barangays as $barangay) {
        expect($barangay->center->latitude)->toBeGreaterThanOrEqual(BarangayRequest::LAT_RANGE[0])->toBeLessThanOrEqual(BarangayRequest::LAT_RANGE[1])
            ->and($barangay->center->longitude)->toBeGreaterThanOrEqual(BarangayRequest::LNG_RANGE[0])->toBeLessThanOrEqual(BarangayRequest::LNG_RANGE[1]);
    }
});

it('offers no delete for categories or barangays', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => preg_match('#^admin/(categories|barangays)(/|$)#', $r->uri()) === 1);

    expect($routes->map(fn ($r) => $r->uri())->all())->toContain('admin/categories', 'admin/barangays')
        ->and($routes->contains(fn ($r) => in_array('DELETE', $r->methods(), true)))->toBeFalse();
});

// --- roles, pages, failures -------------------------------------------------------------

it('refuses a moderator the category and barangay pages and writes with 403', function () {
    $moderator = AF::staff('moderator');
    $before = refState();

    AF::assertForbidden(AF::get($moderator, '/admin/categories'));
    AF::assertForbidden(AF::get($moderator, '/admin/barangays'));
    AF::assertForbidden(refSend($moderator, 'PUT', '/admin/categories/car_wash', ['active' => false], '/admin/categories'));
    AF::assertForbidden(refSend($moderator, 'POST', '/admin/barangays', ['key' => 'bantayan', 'name' => 'Bantayan', 'lat' => 9.31, 'lng' => 123.30, 'radius_m' => 900, 'active' => true], '/admin/barangays'));

    expect(refState())->toBe($before);
});

it('lists categories and barangays for owner and admin (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    $categories = AF::get($staff, '/admin/categories');
    $barangays = AF::get($staff, '/admin/barangays');

    AF::assertPage($categories, 'Admin/Categories/Index');
    AF::assertPage($barangays, 'Admin/Barangays/Index');
    expect(collect(AF::listOf(AF::props($categories), 'categories'))->pluck('key')->all())->toContain('car_wash')
        ->and(collect(AF::listOf(AF::props($barangays), 'barangays'))->pluck('key')->all())->toContain('daro');
})->with(['owner', 'admin']);

it('rolls back the change and the log when the request fails after the log write (:dataset)', function (string $what) {
    $word = ModerationWord::factory()->create(['word' => REF_WORD, 'language' => 'en', 'action' => 'review']);
    $before = refState();
    AF::failAfterLog();

    $response = match ($what) {
        'word' => refWord($this->admin, 'PUT', "/admin/moderation-words/{$word->id}", ['action' => 'block']),
        'category' => refSend($this->admin, 'PUT', '/admin/categories/car_wash', ['active' => false], '/admin/categories'),
        'barangay' => refSend($this->admin, 'PUT', '/admin/barangays/daro', ['active' => false], '/admin/barangays'),
    };

    $response->assertStatus(500);

    expect(refState())->toBe($before);
})->with(['word', 'category', 'barangay']);

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = refState();

    AF::assertRedirectsToSetup(refWord(AF::staff('moderator', twoFactor: false), 'POST', body: ['word' => REF_WORD, 'language' => 'fil', 'action' => 'block']));
    AF::assertRedirectsToLogin(refWord(AF::staff('moderator', active: false), 'POST', body: ['word' => REF_WORD, 'language' => 'fil', 'action' => 'block']));
    AF::assertRedirectsToSetup(refSend(AF::staff('admin', twoFactor: false), 'PUT', '/admin/categories/car_wash', ['active' => false], '/admin/categories'));
    AF::assertRedirectsToLogin(refSend(AF::staff('admin', active: false), 'PUT', '/admin/barangays/daro', ['active' => false], '/admin/barangays'));

    expect(refState())->toBe($before);
});
