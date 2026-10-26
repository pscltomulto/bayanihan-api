<?php

namespace App\Models;

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use App\Services\ModerationFilter;
use Database\Factories\ModerationWordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $word
 * @property ModerationLanguage $language
 * @property ModerationAction $action
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ModerationWord extends Model
{
    /** @use HasFactory<ModerationWordFactory> */
    use HasFactory;

    protected $fillable = ['word', 'language', 'action'];

    protected $hidden = ['word'];

    protected static function booted(): void
    {
        static::saved(fn () => DB::afterCommit(fn () => ModerationFilter::flush()));
        static::deleted(fn () => DB::afterCommit(fn () => ModerationFilter::flush()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'language' => ModerationLanguage::class,
            'action' => ModerationAction::class,
        ];
    }
}
