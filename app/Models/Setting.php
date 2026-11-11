<?php

namespace App\Models;

use App\Support\Settings;
use Database\Factories\SettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A JSON settings group (fees, limits, timers, location, app, fraud), keyed by name.
 *
 * @property string $key
 * @property array<string, mixed> $value
 * @property int|null $updated_by
 * @property Carbon|null $updated_at
 */
class Setting extends Model
{
    /** @use HasFactory<SettingFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    /**
     * Any saved or deleted setting invalidates the cached settings in every process, once committed.
     */
    protected static function booted(): void
    {
        // After commit: a rolled-back change never bumps, and other processes only
        // reload once the new value is visible to them.
        static::saved(fn () => DB::afterCommit(fn () => Settings::bumpVersion()));
        static::deleted(fn () => DB::afterCommit(fn () => Settings::bumpVersion()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'updated_by');
    }
}
