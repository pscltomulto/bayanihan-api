<?php

namespace App\Models;

use App\Enums\IdType;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use Database\Factories\VerificationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An ID + selfie submission. Image paths point at the private disk and are never serialized.
 *
 * @property int $id
 * @property int $user_id
 * @property IdType $id_type
 * @property string|null $id_image_path
 * @property string|null $selfie_path
 * @property VerificationStatus $status
 * @property VerificationRejectReason|null $reject_reason
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $images_purged_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Verification extends Model
{
    /** @use HasFactory<VerificationFactory> */
    use HasFactory;

    protected $fillable = ['id_type'];

    protected $hidden = ['id_image_path', 'selfie_path'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id_type' => IdType::class,
            'status' => VerificationStatus::class,
            'reject_reason' => VerificationRejectReason::class,
            'reviewed_at' => 'datetime',
            'images_purged_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'reviewed_by');
    }
}
