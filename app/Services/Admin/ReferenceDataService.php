<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use App\Models\AdminUser;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\ModerationWord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Moderation words, categories and barangays (decision 0008, Q5, Q22).
 * Categories and barangays are deactivated, never deleted. The word filter
 * and the service-area box are flushed by the models after commit (0004 L-3).
 */
class ReferenceDataService
{
    public const MUNICIPALITY = 'dumaguete';

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
    ) {}

    public function addWord(AdminUser $staff, string $word, ModerationLanguage $language, ModerationAction $action, string $reason): ModerationWord
    {
        return $this->unique('word', fn () => DB::transaction(function () use ($staff, $word, $language, $action, $reason): ModerationWord {
            $this->gate->authorize($staff, AdminAbility::ModerationWordsEdit);

            $row = new ModerationWord(['word' => $word, 'language' => $language, 'action' => $action]);
            $row->save();
            $this->logger->write($staff, AdminAction::ModerationWordChange, $row, $reason, [], [
                'word' => $word, 'language' => $language->value, 'action' => $action->value,
            ]);

            return $row;
        }, 3));
    }

    public function changeWord(AdminUser $staff, ModerationWord $word, ModerationAction $action, string $reason): ModerationWord
    {
        return DB::transaction(function () use ($staff, $word, $action, $reason): ModerationWord {
            $this->gate->authorize($staff, AdminAbility::ModerationWordsEdit);
            $row = ModerationWord::query()->whereKey($word->getKey())->lockForUpdate()->firstOrFail();

            if ($row->action === $action) {
                return $row;
            }

            $before = $row->action->value;
            $row->action = $action;
            $row->save();
            $this->logger->write($staff, AdminAction::ModerationWordChange, $row, $reason, ['action' => $before], ['action' => $action->value]);

            return $row;
        }, 3);
    }

    public function deleteWord(AdminUser $staff, ModerationWord $word, string $reason): void
    {
        DB::transaction(function () use ($staff, $word, $reason): void {
            $this->gate->authorize($staff, AdminAbility::ModerationWordsEdit);
            $row = ModerationWord::query()->whereKey($word->getKey())->lockForUpdate()->firstOrFail();

            $row->delete();
            $this->logger->write($staff, AdminAction::ModerationWordChange, $row, $reason, [
                'word' => $row->word, 'language' => $row->language->value, 'action' => $row->action->value,
            ]);
        }, 3);
    }

    /**
     * @param  array{key: string, label_en: string, label_fil: string, icon: string, sort: int, active: bool}  $attributes
     */
    public function createCategory(AdminUser $staff, array $attributes, string $reason): Category
    {
        return $this->unique('key', fn () => DB::transaction(function () use ($staff, $attributes, $reason): Category {
            $this->gate->authorize($staff, AdminAbility::ReferenceDataEdit);

            $category = new Category($attributes);
            $category->save();
            $this->logger->write($staff, AdminAction::CategoryChange, $category, $reason, [], $attributes);

            return $category;
        }, 3));
    }

    /**
     * @param  array<string, mixed>  $changes  any of label_en, label_fil, icon, sort, active
     */
    public function updateCategory(AdminUser $staff, Category $category, array $changes, string $reason): Category
    {
        return DB::transaction(function () use ($staff, $category, $changes, $reason): Category {
            $this->gate->authorize($staff, AdminAbility::ReferenceDataEdit);
            $row = Category::query()->whereKey($category->getKey())->lockForUpdate()->firstOrFail();

            $row->fill($changes);
            $this->saveLogged($staff, AdminAction::CategoryChange, $row, $reason);

            return $row;
        }, 3);
    }

    /**
     * @param  array{key: string, name: string, lat: float, lng: float, radius_m: int, active: bool}  $attributes
     */
    public function createBarangay(AdminUser $staff, array $attributes, string $reason): Barangay
    {
        return $this->unique('key', fn () => DB::transaction(function () use ($staff, $attributes, $reason): Barangay {
            $this->gate->authorize($staff, AdminAbility::ReferenceDataEdit);

            $barangay = new Barangay([
                'municipality' => self::MUNICIPALITY,
                'key' => $attributes['key'],
                'name' => $attributes['name'],
                'center' => new Point($attributes['lat'], $attributes['lng'], 4326),
                'radius_m' => $attributes['radius_m'],
                'active' => $attributes['active'],
            ]);
            $barangay->save();
            $this->logger->write($staff, AdminAction::BarangayChange, $barangay, $reason, [], $attributes);

            return $barangay;
        }, 3));
    }

    /**
     * @param  array<string, mixed>  $changes  any of name, radius_m, active, and lat with lng
     */
    public function updateBarangay(AdminUser $staff, Barangay $barangay, array $changes, string $reason): Barangay
    {
        return DB::transaction(function () use ($staff, $barangay, $changes, $reason): Barangay {
            $this->gate->authorize($staff, AdminAbility::ReferenceDataEdit);
            $row = Barangay::query()->whereKey($barangay->getKey())->lockForUpdate()->firstOrFail();

            $before = [];
            $after = [];

            if (isset($changes['lat'], $changes['lng'])) {
                $center = $row->center;

                if (abs($center->latitude - $changes['lat']) > 1e-9 || abs($center->longitude - $changes['lng']) > 1e-9) {
                    $before = ['lat' => $center->latitude, 'lng' => $center->longitude];
                    $after = ['lat' => $changes['lat'], 'lng' => $changes['lng']];
                    $row->center = new Point($changes['lat'], $changes['lng'], 4326);
                }
            }

            unset($changes['lat'], $changes['lng']);
            $row->fill($changes);
            $this->saveLogged($staff, AdminAction::BarangayChange, $row, $reason, $before, $after);

            return $row;
        }, 3);
    }

    /**
     * Saves the dirty fields of a locked row and logs them; a save that changes nothing writes nothing.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function saveLogged(AdminUser $staff, AdminAction $action, Model $row, string $reason, array $before = [], array $after = []): void
    {
        foreach (array_keys($row->getDirty()) as $field) {
            if ($field === 'center') {
                continue;
            }

            $before[$field] = $row->getOriginal($field);
            $after[$field] = $row->getAttribute($field);
        }

        if ($after === []) {
            return;
        }

        $row->save();
        $this->logger->write($staff, $action, $row, $reason, $before, $after);
    }

    /**
     * A duplicate that slipped past the form's unique rule (two staff at once) is the same validation error.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     *
     * @throws ValidationException
     */
    private function unique(string $field, callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$field => "The {$field} has already been taken."]);
        }
    }
}
