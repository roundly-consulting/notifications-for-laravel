<?php

declare(strict_types=1);

namespace RoundlyConsulting\Notifications\Contracts;

use RoundlyConsulting\Notifications\DataTransferObjects\MailAttempt;

/**
 * A ThrottlesMail that takes back an attempt the transport refused, so a failed send doesn't
 * spend the rate limit and its retry isn't held for a window the failure used up. Optional:
 * a throttle without it keeps the count. `DefaultMailThrottle` implements it.
 */
interface RefundsMailAttempts
{
    /**
     * Gives back what `attempt()` counted for this mail (asked only after it answered null).
     */
    public function refund(MailAttempt $attempt): void;
}
