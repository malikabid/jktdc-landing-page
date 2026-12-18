<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Thrown when SMTP delivery fails. The message is safe to show to callers.
 *
 * $details holds diagnostic fields (exception class, PHPMailer ErrorInfo, SMTP
 * reply code). It is returned only to the super-admin test-email endpoint when
 * SMTP debug errors are on. Never log it, and never include the SMTP password.
 */
final class MailDeliveryException extends RuntimeException
{
    /** @var array<string, string|int> */
    public array $details;

    /**
     * @param array<string, string|int> $details
     */
    public function __construct(string $message, array $details = [])
    {
        parent::__construct($message);
        $this->details = $details;
    }
}
