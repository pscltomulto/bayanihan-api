<?php

namespace Database\Factories;

use App\Enums\IdType;
use App\Enums\VerificationStatus;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A pending ID check. Paths point at the private disk; no real images exist.
 *
 * @extends Factory<Verification>
 */
class VerificationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $folder = 'verifications/'.Str::lower((string) Str::ulid());

        return [
            'user_id' => User::factory(),
            'id_type' => IdType::Philsys,
            'id_image_path' => $folder.'/id.jpg',
            'selfie_path' => $folder.'/selfie.jpg',
            'status' => VerificationStatus::Pending,
            'reject_reason' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'images_purged_at' => null,
        ];
    }
}
