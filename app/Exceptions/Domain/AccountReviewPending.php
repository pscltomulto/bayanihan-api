<?php

namespace App\Exceptions\Domain;

/**
 * Posting is paused while a dormant review is pending or a tier-2 account is
 * stamped for re-verification (decision 0010, O8).
 */
class AccountReviewPending extends DomainException
{
    /**
     * @param  'dormant_review'|'reverify_required'  $reason
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason === 'dormant_review'
            ? 'Your account is being reviewed. You can post again once the review is done.'
            : 'Please verify your ID again before posting a new task.');
    }

    public function errorCode(): string
    {
        return 'ACCOUNT_REVIEW_PENDING';
    }

    public function errors(): array
    {
        return ['reason' => $this->reason];
    }
}
