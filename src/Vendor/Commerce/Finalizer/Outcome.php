<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Finalizer;

final class Outcome
{
    public const NO_SESSION = 'no_session';
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const AUTHORIZED = 'authorized';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const ALREADY_FINAL = 'already_final';
    public const VOIDED = 'voided';
    public const NEEDS_REVIEW = 'needs_review';
    public const REJECTED = 'rejected';
}
