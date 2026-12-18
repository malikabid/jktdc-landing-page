<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ModuleSetting;
use Monolog\Logger;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;
use Slim\Views\Twig;

class Mailer implements NotificationChannel
{
    private SettingsCrypto $crypto;
    private Logger $logger;
    private ?Twig $twig;
    private string $appEnv;
    /** @var callable|null */
    private $mailerFactory;

    public function __construct(
        SettingsCrypto $crypto,
        Logger $logger,
        ?Twig $twig = null,
        ?string $appEnv = null,
        ?callable $mailerFactory = null
    ) {
        $this->crypto = $crypto;
        $this->logger = $logger;
        $this->twig = $twig;
        $this->appEnv = $appEnv ?? (string) ($_ENV['APP_ENV'] ?? 'production');
        $this->mailerFactory = $mailerFactory;
    }

    public function send(string $recipient, string $subject, string $body, array $options = []): bool
    {
        $config = $this->loadSmtpConfig($options['smtp_override'] ?? []);

        return $this->deliver($config, $recipient, $subject, $body, $options);
    }

    /**
     * Render a Twig email template and send it via SMTP.
     */
    public function sendTemplate(
        string $recipient,
        string $subject,
        string $template,
        array $context = [],
        array $options = []
    ): bool {
        if ($this->twig === null) {
            throw new RuntimeException('Twig renderer is not configured on Mailer.');
        }

        $htmlBody = $this->twig->fetch($template, $context);

        return $this->send($recipient, $subject, $htmlBody, $options);
    }

    /**
     * Send a test message using the currently saved SMTP module settings.
     * Intended for the super-admin settings "Send test email" action.
     */
    public function sendTestEmail(string $recipient): bool
    {
        $subject = 'Kashmir Tourism Booking Module - SMTP Test';
        $body = '<p>This is a test email from the Directorate of Tourism Kashmir Booking Module.</p>'
            . '<p>Your SMTP configuration is working correctly.</p>';

        return $this->send($recipient, $subject, $body, [
            'text_body' => "This is a test email from the Directorate of Tourism Kashmir Booking Module.\n"
                . 'Your SMTP configuration is working correctly.',
        ]);
    }

    /**
     * Dev-only helper for local/staging testing (e.g. against Mailpit) without
     * persisting test credentials in production.
     */
    public function sendDevTestEmail(string $recipient, array $smtpOverride = []): bool
    {
        if ($this->appEnv === 'production') {
            throw new RuntimeException('Dev test email sender is disabled in production.');
        }

        $subject = 'Kashmir Tourism Booking Module - Dev Test Email';
        $body = '<p>Dev-only SMTP test message.</p>';

        return $this->send($recipient, $subject, $body, [
            'smtp_override' => $smtpOverride,
            'text_body' => 'Dev-only SMTP test message.',
        ]);
    }

    /**
     * Load SMTP configuration from module_settings (decrypting the password),
     * optionally overlaid with explicit test overrides.
     *
     * @return array{
     *   host: string,
     *   port: int,
     *   encryption: string,
     *   username: string,
     *   password: string,
     *   from_address: string,
     *   from_name: string
     * }
     */
    private function loadSmtpConfig(array $overrides = []): array
    {
        $encryptedPassword = ModuleSetting::getValue(ModuleSetting::KEY_SMTP_PASSWORD, '');
        $password = $encryptedPassword !== '' ? $this->crypto->decrypt($encryptedPassword) : '';

        return [
            'host' => (string) ($overrides['host'] ?? ModuleSetting::getValue(ModuleSetting::KEY_SMTP_HOST, '')),
            'port' => (int) ($overrides['port'] ?? ModuleSetting::getInt(ModuleSetting::KEY_SMTP_PORT, 587)),
            'encryption' => strtolower((string) (
                $overrides['encryption']
                ?? ModuleSetting::getValue(ModuleSetting::KEY_SMTP_ENCRYPTION, 'tls')
            )),
            'username' => (string) (
                $overrides['username'] ?? ModuleSetting::getValue(ModuleSetting::KEY_SMTP_USERNAME, '')
            ),
            'password' => (string) ($overrides['password'] ?? $password),
            'from_address' => (string) (
                $overrides['from_address'] ?? ModuleSetting::getValue(ModuleSetting::KEY_MAIL_FROM_ADDRESS, '')
            ),
            'from_name' => (string) (
                $overrides['from_name']
                ?? ModuleSetting::getValue(ModuleSetting::KEY_MAIL_FROM_NAME, 'Kashmir Tourism')
            ),
        ];
    }

    private function deliver(
        array $config,
        string $recipient,
        string $subject,
        string $htmlBody,
        array $options = []
    ): bool {
        if (trim($config['host']) === '') {
            throw new RuntimeException('SMTP host is not configured.');
        }

        if (trim($config['from_address']) === '' || !filter_var($config['from_address'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Mail from address is not configured or invalid.');
        }

        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Recipient email address is invalid.');
        }

        $mail = $this->mailerFactory !== null
            ? ($this->mailerFactory)()
            : new PHPMailer(true);

        try {
            $mail->isSMTP();
            $mail->Host = $config['host'];
            $mail->Port = $config['port'];
            $mail->CharSet = PHPMailer::CHARSET_UTF8;

            if ($config['encryption'] === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($config['encryption'] === 'tls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            if ($config['username'] !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $config['username'];
                $mail->Password = $config['password'];
            } else {
                $mail->SMTPAuth = false;
            }

            $mail->setFrom($config['from_address'], $config['from_name']);
            $mail->addAddress($recipient);

            if (!empty($options['reply_to']) && filter_var($options['reply_to'], FILTER_VALIDATE_EMAIL)) {
                $mail->addReplyTo($options['reply_to']);
            }

            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $htmlBody;
            $mail->AltBody = (string) ($options['text_body'] ?? trim(strip_tags($htmlBody)));

            $mail->send();

            return true;
        } catch (PHPMailerException $e) {
            // Never log or rethrow ErrorInfo or guest email addresses.
            $logContext = [
                'exception' => get_class($e),
            ];
            $smtpCode = $this->extractSmtpReplyCode($mail);
            if ($smtpCode !== null) {
                $logContext['smtp_code'] = $smtpCode;
            }

            $this->logger->error('SMTP delivery failed', $logContext);

            $details = [
                'exception' => get_class($e),
                'error_info' => (string) $mail->ErrorInfo,
            ];
            if ($smtpCode !== null) {
                $details['smtp_code'] = $smtpCode;
            }
            throw new MailDeliveryException('Email delivery failed', $details);
        }
    }

    private function extractSmtpReplyCode(PHPMailer $mail): ?int
    {
        $smtp = $mail->getSMTPInstance();
        $error = $smtp->getError();

        if (is_array($error) && !empty($error['smtp_code'])) {
            $code = (int) $error['smtp_code'];
            if ($code >= 100 && $code <= 599) {
                return $code;
            }
        }

        $lastReply = (string) $smtp->getLastReply();
        if (preg_match('/^\s*([1-5]\d{2})\b/', $lastReply, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }
}
