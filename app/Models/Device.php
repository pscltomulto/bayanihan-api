<?php

namespace App\Models;

use App\Enums\DevicePlatform;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $personal_access_token_id
 * @property string $fcm_token
 * @property DevicePlatform $platform
 * @property string|null $app_version
 * @property Carbon $last_seen_at
 */
class Device extends Model
{
    /** @use HasFactory<DeviceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['fcm_token', 'platform', 'app_version'];

    protected $hidden = ['fcm_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => DevicePlatform::class,
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
