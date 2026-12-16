<?php

declare(strict_types=1);

namespace RoundlyConsulting\Notifications\Tests\Fixtures\App\Mail;

use Carbon\CarbonImmutable;
use RoundlyConsulting\Notifications\Contracts\RefundsMailAttempts;
use RoundlyConsulting\Notifications\Contracts\ThrottlesMail;
use RoundlyConsulting\Notifications\DataTransferObjects\MailAttempt;

/**
 * A host throttle that takes refunds: records every attempt and every refund.
 */
final class RefundingThrottle implements RefundsMailAttempts, ThrottlesMail
{
    /** @var list<MailAttempt> */
    public static array $attempts = [];

    /** @var list<MailAttempt> */
    public static array $refunds = [];

    public function attempt(MailAttempt $attempt): ?CarbonImmutable
    {
        self::$attempts[] = $attempt;

        return null;
    }

    public function refund(MailAttempt $attempt): void
    {
        self::$refunds[] = $attempt;
    }
}
