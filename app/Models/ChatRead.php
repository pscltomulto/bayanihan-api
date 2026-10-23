<?php

namespace App\Models;

use App\Models\Concerns\HasCompositePrimaryKey;
use Database\Factories\ChatReadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Read marker per task chat and user. Primary key (task_id, user_id).
 *
 * @property int $task_id
 * @property int $user_id
 * @property int|null $last_read_message_id
 * @property Carbon|null $updated_at
 */
class ChatRead extends Model
{
    use HasCompositePrimaryKey;

    /** @use HasFactory<ChatReadFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    protected $table = 'chat_reads';

    protected $primaryKey = 'task_id';

    public $incrementing = false;

    protected $guarded = ['*'];

    public function compositeKeyColumns(): array
    {
        return ['task_id', 'user_id'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_read_message_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<ChatMessage, $this>
     */
    public function lastReadMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'last_read_message_id');
    }
}
