<?php

namespace App\Models;

use Database\Factories\DisputeEvidenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $dispute_id
 * @property int $user_id
 * @property string $path
 * @property Carbon $created_at
 */
class DisputeEvidence extends Model
{
    /** @use HasFactory<DisputeEvidenceFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'dispute_evidence';

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Dispute, $this>
     */
    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
