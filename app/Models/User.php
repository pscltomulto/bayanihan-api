<?php

namespace App\Models;

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Services\ConsentService;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * An app user (poster and/or worker), authenticated by phone OTP, then a Sanctum
 * token or, from the web app, a cookie session.
 *
 * @property int $id
 * @property string $ulid
 * @property string $phone
 * @property Carbon|null $phone_verified_at
 * @property string|null $display_name
 * @property string|null $photo_path
 * @property int|null $barangay_id
 * @property string|null $bio
 * @property Language $language
 * @property Tier $tier
 * @property string|null $legal_name
 * @property Carbon|null $birth_date
 * @property UserStatus $status
 * @property string|null $suspended_reason
 * @property Carbon|null $last_active_at
 * @property Carbon|null $reverify_required_at
 * @property Carbon|null $dormant_review_required_at
 * @property int $session_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUlids, Notifiable, SoftDeletes;

    public const SESSION_VERSION_KEY = 'app.session_version';

    protected $table = 'users';

    protected $fillable = ['display_name', 'bio', 'language', 'barangay_id'];

    protected $hidden = ['phone', 'legal_name', 'birth_date', 'suspended_reason', 'last_active_at', 'deleted_at'];

    /**
     * The users table has no remember_token column; an empty name stops Laravel writing one.
     */
    protected $rememberTokenName = '';

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * The closed system user that owns the platform (fee) wallet.
     */
    public function isPlatform(): bool
    {
        return $this->phone === config('bayanihan.platform_user_phone');
    }

    /**
     * Users other users may see: not closed and not the platform account
     * (soft-deleted users are already excluded).
     *
     * @param  Builder<User>  $query
     */
    public function scopeVisibleToPublic(Builder $query): void
    {
        $query->where('status', '!=', UserStatus::Closed->value)
            ->where('phone', '!=', config('bayanihan.platform_user_phone'));
    }

    /**
     * Tier 1 fields still empty, in display order (decision 0003: all four are required).
     *
     * @return list<string>
     */
    public function missingProfileFields(): array
    {
        return array_keys(array_filter([
            'display_name' => blank($this->display_name),
            'photo' => blank($this->photo_path),
            'barangay' => $this->barangay_id === null,
            'bio' => blank($this->bio),
        ]));
    }

    /**
     * Why a new post from this account would be refused, or null. The order is
     * the gates' precedence: EnsureUserIsActive, EnsureConsentCurrent (decision
     * 0012), then TaskService::create (decision 0010, O8); a tier-1 stamp has
     * no ID to re-check, so it does not block.
     *
     * @return 'suspended'|'closed'|'consent_required'|'tier_too_low'|'dormant_review'|'reverify_required'|null
     */
    public function postBlockedReason(): ?string
    {
        return match (true) {
            $this->status === UserStatus::Suspended => 'suspended',
            $this->status !== UserStatus::Active => 'closed',
            app(ConsentService::class)->needsTerms($this) => 'consent_required',
            $this->tier === Tier::PhoneVerified => 'tier_too_low',
            $this->dormant_review_required_at !== null => 'dormant_review',
            $this->reverify_required_at !== null && $this->tier === Tier::IdVerified => 'reverify_required',
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'language' => Language::class,
            'tier' => Tier::class,
            'birth_date' => 'date',
            'status' => UserStatus::class,
            'last_active_at' => 'datetime',
            'reverify_required_at' => 'datetime',
            'dormant_review_required_at' => 'datetime',
            'session_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Barangay, $this>
     */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    /**
     * @return HasOne<Wallet, $this>
     */
    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    /**
     * @return HasOne<UserStats, $this>
     */
    public function stats(): HasOne
    {
        return $this->hasOne(UserStats::class);
    }

    /**
     * @return BelongsToMany<Category, $this>
     */
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'user_skills');
    }

    /**
     * @return HasMany<UserCategoryStat, $this>
     */
    public function categoryStats(): HasMany
    {
        return $this->hasMany(UserCategoryStat::class);
    }

    /**
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * @return HasMany<PayoutAccount, $this>
     */
    public function payoutAccounts(): HasMany
    {
        return $this->hasMany(PayoutAccount::class);
    }

    /**
     * @return HasMany<Consent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    /**
     * @return HasMany<Verification, $this>
     */
    public function verifications(): HasMany
    {
        return $this->hasMany(Verification::class);
    }

    /**
     * The most recent submission (by created_at, then id).
     *
     * @return HasOne<Verification, $this>
     */
    public function latestVerification(): HasOne
    {
        return $this->hasOne(Verification::class)->latestOfMany(['created_at', 'id']);
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function postedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'poster_id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function workedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'worker_id');
    }

    /**
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class, 'worker_id');
    }

    /**
     * @return HasMany<CashIn, $this>
     */
    public function cashIns(): HasMany
    {
        return $this->hasMany(CashIn::class);
    }

    /**
     * @return HasMany<CashOut, $this>
     */
    public function cashOuts(): HasMany
    {
        return $this->hasMany(CashOut::class);
    }

    /**
     * @return HasMany<Rating, $this>
     */
    public function ratingsReceived(): HasMany
    {
        return $this->hasMany(Rating::class, 'to_user_id');
    }

    /**
     * @return HasMany<Rating, $this>
     */
    public function ratingsGiven(): HasMany
    {
        return $this->hasMany(Rating::class, 'from_user_id');
    }
}
