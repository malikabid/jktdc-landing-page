<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Abstraction for outbound guest/admin notifications (email now, WhatsApp later).
 */
interface NotificationChannel
{
    /**
     * Deliver a notification to a recipient.
     *
     * @param string $recipient Destination address or channel identifier
     * @param string $subject   Notification subject / summary
     * @param string $body      Rendered message body
     * @param array  $options   Optional channel-specific metadata (e.g. text_body, reply_to)
     */
    public function send(string $recipient, string $subject, string $body, array $options = []): bool;
}
