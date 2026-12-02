<?php

namespace App\Models;

use App\Enums\ConsentKind;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Database\Factories\ConsentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One accepted text version (decision 0012). Insert-only evidence: only
 * App\Services\ConsentService writes it, and a declined screen writes nothing.
 *
 * @property int $id
 * @property int $user_id
 * @property ConsentKind $kind
 * @property string $version
 * @property int|null $verification_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property CarbonImmutable $accepted_at
 */
class Consent extends Model
{
    /** @use HasFactory<ConsentFactory> */
    use HasFactory, InsertOnly;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['ip', 'user_agent'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ConsentKind::class,
            'accepted_at' => 'immutable_datetime',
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
     * @return BelongsTo<Verification, $this>
     */
    public function verification(): BelongsTo
    {
        return $this->belongsTo(Verification::class);
    }
}
