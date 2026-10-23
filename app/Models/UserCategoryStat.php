<?php

namespace App\Models;

use App\Models\Concerns\HasCompositePrimaryKey;
use Database\Factories\UserCategoryStatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-user, per-category completion and rating totals. Primary key (user_id, category_id).
 *
 * @property int $user_id
 * @property int $category_id
 * @property int $completed_count
 * @property int $rating_sum
 * @property int $rating_count
 */
class UserCategoryStat extends Model
{
    use HasCompositePrimaryKey;

    /** @use HasFactory<UserCategoryStatFactory> */
    use HasFactory;

    protected $table = 'user_category_stats';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];

    public function compositeKeyColumns(): array
    {
        return ['user_id', 'category_id'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed_count' => 'integer',
            'rating_sum' => 'integer',
            'rating_count' => 'integer',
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
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
