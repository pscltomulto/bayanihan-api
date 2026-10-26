<?php

namespace App\Services;

use App\Enums\Tier;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\User;
use App\Support\JpegImage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The user's own profile: fields, photo, skills and the tier 0 → 1 step.
 * The tier only goes up here (decision 0003, defaults 1 and 2).
 */
class ProfileService
{
    public const PHOTO_DISK = 'public';

    public const PHOTO_MAX_SIDE = 1024;

    /**
     * @param  array{display_name?: string|null, bio?: string|null, language?: string, barangay?: string|null}  $data  validated fields; barangay is a barangay key
     */
    public function update(User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data): User {
            $user = $this->lock($user);

            if (array_key_exists('barangay', $data)) {
                $key = $data['barangay'];
                unset($data['barangay']);
                $data['barangay_id'] = $key === null ? null : Barangay::query()->where('key', $key)->where('active', true)->value('id');
            }

            $user->fill($data);
            $this->raiseTier($user);
            $user->save();

            return $user;
        });
    }

    /**
     * Store the photo, re-encoded as JPEG, under users/{ulid}/ with a random name
     * and delete the old one.
     */
    public function updatePhoto(User $user, UploadedFile $photo): User
    {
        $jpeg = JpegImage::reencode($photo, 'photo', self::PHOTO_MAX_SIDE);
        $path = "users/{$user->ulid}/".Str::random(40).'.jpg';

        if (! Storage::disk(self::PHOTO_DISK)->put($path, $jpeg)) {
            throw new RuntimeException('The photo could not be stored.');
        }

        try {
            [$user, $old] = DB::transaction(function () use ($user, $path): array {
                $user = $this->lock($user);
                $old = $user->photo_path;

                $user->forceFill(['photo_path' => $path]);
                $this->raiseTier($user);
                $user->save();

                return [$user, $old];
            });
        } catch (Throwable $e) {
            Storage::disk(self::PHOTO_DISK)->delete($path);

            throw $e;
        }

        if ($old !== null && $old !== $path) {
            Storage::disk(self::PHOTO_DISK)->delete($old);
        }

        return $user;
    }

    /**
     * Replace the skills with the given active category keys (validated: at most 5).
     *
     * @param  list<string>  $keys
     * @return Collection<int, Category>
     */
    public function syncSkills(User $user, array $keys): Collection
    {
        return DB::transaction(function () use ($user, $keys): Collection {
            $user = $this->lock($user);
            $user->skills()->sync(Category::query()->whereIn('key', $keys)->where('active', true)->pluck('id'));

            return $user->skills()->orderBy('sort')->orderBy('key')->get();
        });
    }

    private function lock(User $user): User
    {
        return User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
    }

    private function raiseTier(User $user): void
    {
        if ($user->tier === Tier::PhoneVerified && $user->missingProfileFields() === []) {
            $user->tier = Tier::ProfileComplete;
        }
    }
}
