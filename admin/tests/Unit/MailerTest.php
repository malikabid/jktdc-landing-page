<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ModuleSetting;
use App\Services\Mailer;
use App\Services\SettingsCrypto;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailerTest extends TestCase
{
    private Capsule $capsule;
    private SettingsCrypto $crypto;
    private Logger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('module_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        $this->crypto = new SettingsCrypto(SettingsCrypto::generateKey());
        $this->logger = new Logger('test');
        $this->logger->pushHandler(new NullHandler());
    }

    public function testDevTestEmailIsBlockedInProduction(): void
    {
        $mailer = new Mailer($this->crypto, $this->logger, null, 'production');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('disabled in production');
        $mailer->sendDevTestEmail('admin@example.com');
    }

    public function testSendFailsWhenSmtpHostIsMissing(): void
    {
        ModuleSetting::create([
            'key' => ModuleSetting::KEY_SMTP_HOST,
            'value' => '',
            'is_secret' => false,
        ]);

        $mailer = new Mailer($this->crypto, $this->logger, null, 'development');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SMTP host is not configured');
        $mailer->send('guest@example.com', 'Subject', '<p>Hi</p>');
    }

    public function testSendFailsWhenFromAddressIsInvalid(): void
    {
        ModuleSetting::create(['key' => ModuleSetting::KEY_SMTP_HOST, 'value' => 'localhost', 'is_secret' => false]);
        ModuleSetting::create(['key' => ModuleSetting::KEY_MAIL_FROM_ADDRESS, 'value' => '', 'is_secret' => false]);
        ModuleSetting::create([
            'key' => ModuleSetting::KEY_SMTP_PASSWORD,
            'value' => $this->crypto->encrypt('smtp-secret'),
            'is_secret' => true,
        ]);

        $mailer = new Mailer($this->crypto, $this->logger, null, 'development');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mail from address is not configured or invalid');
        $mailer->send('guest@example.com', 'Subject', '<p>Hi</p>');
    }

    public function testFailedSendDoesNotLeakRecipientEmailInLogsOrException(): void
    {
        $guestEmail = 'guest.private@example.com';
        $this->seedValidSmtpSettings();

        $testHandler = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($testHandler);

        $fakeSmtp = new class extends SMTP {
            public function getError(): array
            {
                return [
                    'error' => 'RCPT TO command failed',
                    'detail' => '5.1.1 <guest.private@example.com>: Recipient address rejected',
                    'smtp_code' => 550,
                    'smtp_code_ex' => '5.1.1',
                ];
            }

            public function getLastReply(): string
            {
                return '550 5.1.1 <guest.private@example.com>: Recipient address rejected';
            }
        };

        $factory = static function () use ($fakeSmtp): PHPMailer {
            $mail = new class (true) extends PHPMailer {
                public function send(): bool
                {
                    $this->ErrorInfo = 'The following recipients failed: guest.private@example.com';
                    throw new PHPMailerException($this->ErrorInfo, self::STOP_CRITICAL);
                }
            };
            $mail->setSMTPInstance($fakeSmtp);

            return $mail;
        };

        $mailer = new Mailer($this->crypto, $logger, null, 'development', $factory);

        try {
            $mailer->send($guestEmail, 'Booking Confirmation', '<p>Hello</p>');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Email delivery failed', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($guestEmail, $e->getMessage());
        }

        $records = $testHandler->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('SMTP delivery failed', $records[0]->message);
        $this->assertSame([
            'exception' => PHPMailerException::class,
            'smtp_code' => 550,
        ], $records[0]->context);
        $this->assertStringNotContainsString($guestEmail, json_encode($records[0]->context));
    }

    public function testFailedSendWithoutSmtpReplyCodeLogsOnlyExceptionClass(): void
    {
        $guestEmail = 'another.guest@example.com';
        $this->seedValidSmtpSettings();

        $testHandler = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($testHandler);

        $factory = static function (): PHPMailer {
            return new class (true) extends PHPMailer {
                public function send(): bool
                {
                    $this->ErrorInfo = 'SMTP connect() failed for another.guest@example.com';
                    throw new PHPMailerException($this->ErrorInfo, self::STOP_CRITICAL);
                }
            };
        };

        $mailer = new Mailer($this->crypto, $logger, null, 'development', $factory);

        try {
            $mailer->send($guestEmail, 'OTP Code', '<p>123456</p>');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Email delivery failed', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($guestEmail, $e->getMessage());
        }

        $records = $testHandler->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame(['exception' => PHPMailerException::class], $records[0]->context);
        $this->assertStringNotContainsString($guestEmail, json_encode($records[0]->context));
    }

    private function seedValidSmtpSettings(): void
    {
        ModuleSetting::create(['key' => ModuleSetting::KEY_SMTP_HOST, 'value' => 'localhost', 'is_secret' => false]);
        ModuleSetting::create(['key' => ModuleSetting::KEY_SMTP_PORT, 'value' => '1025', 'is_secret' => false]);
        ModuleSetting::create(['key' => ModuleSetting::KEY_SMTP_ENCRYPTION, 'value' => 'none', 'is_secret' => false]);
        ModuleSetting::create([
            'key' => ModuleSetting::KEY_MAIL_FROM_ADDRESS,
            'value' => 'noreply@example.com',
            'is_secret' => false,
        ]);
        ModuleSetting::create([
            'key' => ModuleSetting::KEY_MAIL_FROM_NAME,
            'value' => 'Kashmir Tourism',
            'is_secret' => false,
        ]);
    }
}
