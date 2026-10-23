<?php

namespace App\Models;

use Database\Factories\ApplicationMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pre-acceptance question/answer between poster and applicant.
 *
 * @property int $id
 * @property int $application_id
 * @property int $sender_id
 * @property string $body
 * @property Carbon $created_at
 */
class ApplicationMessage extends Model
{
    /** @use HasFactory<ApplicationMessageFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['body'];

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
