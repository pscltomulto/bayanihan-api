<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    public const LAST_USED_RESOLUTION_SECONDS = 60;

    /**
     * Sanctum stamps last_used_at on every request. A stored stamp under a minute
     * old is accurate enough for the 90-day idle expiry, so that write is skipped.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        $stored = $this->getOriginal('last_used_at');

        if ($this->exists && array_keys($this->getDirty()) === ['last_used_at']
            && $stored !== null && $stored->gt(now()->subSeconds(self::LAST_USED_RESOLUTION_SECONDS))) {
            return true;
        }

        return parent::save($options);
    }
}
