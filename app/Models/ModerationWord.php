<?php

namespace App\Models;

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use Database\Factories\ModerationWordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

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
