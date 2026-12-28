<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BookingController;
use App\Controllers\BookingSettingsController;
use App\Controllers\PropertyController;
use App\Models\ModuleSetting;
use App\Models\User;
use App\Services\AvailabilityService;
use App\Services\BookingStatusService;
use App\Services\JwtService;
use App\Services\MailDeliveryException;
use App\Services\Mailer;
use App\Services\PrivateStorage;
use App\Services\RateLimiter;
use App\Services\SettingsCrypto;
use DI\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Views\Twig;

abstract class BookingAppTestCase extends TestCase
{
    protected Capsule $capsule;
    protected App $app;
    protected JwtService $jwt;
    protected SettingsCrypto $crypto;
    protected string $tempBasePath;
    /** @var list<array{recipient: string, subject: string, template: string, context: array, html: string}> */
    protected array $capturedEmails = [];
    protected ?MailDeliveryException $testMailFailure = null;

    protected User $superAdmin;
    protected User $admin;
    protected User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempBasePath = sys_get_temp_dir() . '/dotk_phase2_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempBasePath . '/pub/properties', 0755, true);

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $this->createSchema();
        $this->seedUsersAndSettings();

        $settingsKey = SettingsCrypto::generateKey();
        $this->crypto = new SettingsCrypto($settingsKey);
        $this->jwt = new JwtService([
            'secret' => str_repeat('a', 64),
            'algorithm' => 'HS256',
            'expiration' => 3600,
        ]);

        $this->app = $this->buildApp($settingsKey);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempBasePath);
        parent::tearDown();
    }

    protected function request(
        string $method,
        string $path,
        ?User $user = null,
        ?array $jsonBody = null,
        array $uploadedFiles = [],
        array $headers = [],
        ?array $formBody = null
    ): ResponseInterface {
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest($method, $path);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($user !== null) {
            $token = $this->jwt->generateToken([
                'user_id' => $user->id,
                'role' => $user->role,
            ]);
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }

        if ($jsonBody !== null) {
            $stream = (new StreamFactory())->createStream((string) json_encode($jsonBody));
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($stream)
                ->withParsedBody($jsonBody);
        } elseif ($formBody !== null) {
            $request = $request->withParsedBody($formBody);
        }

        if (!empty($uploadedFiles)) {
            $request = $request->withUploadedFiles($uploadedFiles);
        }

        return $this->app->handle($request);
    }

    protected function decodeJson(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true);
    }

    private function buildApp(string $settingsKey): App
    {
        $container = new Container();
        $logger = new Logger('test');
        $logger->pushHandler(new NullHandler());

        $container->set('settings', [
            'displayErrorDetails' => true,
            'app' => [
                'version' => 'test',
                'name' => 'DOTK Admin',
                'base_path' => $this->tempBasePath,
                'env' => 'testing',
                'settings_key' => $settingsKey,
            ],
        ]);
        $container->set('db', $this->capsule);
        $container->set('logger', $logger);
        $container->set('jwt', $this->jwt);
        $twig = Twig::create(__DIR__ . '/../../templates', ['cache' => false]);
        $captured = &$this->capturedEmails;
        $testFailure = &$this->testMailFailure;
        $mailer = new class ($this->crypto, $logger, $twig, 'testing', $captured, $testFailure) extends Mailer {
            /** @var list<array> */
            private array $sink;
            private Twig $view;
            private ?MailDeliveryException $testFailure;

            public function __construct(
                SettingsCrypto $crypto,
                Logger $logger,
                Twig $twig,
                string $appEnv,
                array &$sink,
                ?MailDeliveryException &$testFailure
            ) {
                parent::__construct($crypto, $logger, $twig, $appEnv);
                $this->view = $twig;
                $this->sink = &$sink;
                $this->testFailure = &$testFailure;
            }

            public function sendTemplate(
                string $recipient,
                string $subject,
                string $template,
                array $context = [],
                array $options = []
            ): bool {
                $html = $this->view->fetch($template, $context);
                $this->sink[] = [
                    'recipient' => $recipient,
                    'subject' => $subject,
                    'template' => $template,
                    'context' => $context,
                    'html' => $html,
                ];

                return true;
            }

            public function sendTestEmail(string $recipient): bool
            {
                if ($this->testFailure !== null) {
                    throw $this->testFailure;
                }
                $this->sink[] = [
                    'recipient' => $recipient,
                    'subject' => 'Kashmir Tourism Booking Module - Test Email',
                    'template' => 'test-email',
                    'context' => [],
                    'html' => '<p>Test email</p>',
                ];

                return true;
            }
        };

        $container->set('view', $twig);
        $container->set(SettingsCrypto::class, $this->crypto);
        $container->set(PrivateStorage::class, new PrivateStorage($this->tempBasePath . '/private'));
        $container->set(RateLimiter::class, new RateLimiter($this->capsule->getConnection()));
        $container->set(AvailabilityService::class, new AvailabilityService());
        $container->set(BookingStatusService::class, new BookingStatusService($this->capsule->getConnection()));
        $container->set(Mailer::class, $mailer);

        $container->set(
            PropertyController::class,
            new PropertyController($this->tempBasePath, $container->get(PrivateStorage::class))
        );
        $container->set(
            BookingSettingsController::class,
            new BookingSettingsController(
                $this->crypto,
                $mailer,
                $this->capsule->getConnection(),
                $container->get(RateLimiter::class)
            )
        );
        $container->set(
            BookingController::class,
            new BookingController(
                $container->get(AvailabilityService::class),
                $container->get(BookingStatusService::class),
                $container->get(RateLimiter::class),
                $container->get(PrivateStorage::class),
                $this->crypto,
                $mailer,
                $logger,
                $this->capsule->getConnection()
            )
        );

        AppFactory::setContainer($container);
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $routes = require __DIR__ . '/../../config/routes.php';
        $routes($app);

        return $app;
    }

    private function createSchema(): void
    {
        $schema = $this->capsule->getConnection()->getSchemaBuilder();

        $schema->create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username', 100)->unique();
            $table->string('email', 255)->unique();
            $table->string('password', 255);
            $table->string('full_name', 255);
            $table->string('role', 30)->default('editor');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        $schema->create('properties', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title', 255);
            $table->string('slug', 255)->unique();
            $table->string('type', 50);
            $table->string('district', 100);
            $table->text('address');
            $table->string('map_url', 500)->nullable();
            $table->text('description')->nullable();
            $table->decimal('price_per_day', 10, 2);
            $table->decimal('advance_amount', 10, 2)->nullable();
            $table->unsignedInteger('capacity')->default(1);
            $table->text('amenities')->nullable();
            $table->boolean('is_available')->default(true);
            $table->string('unavailable_reason', 500)->nullable();
            $table->unsignedInteger('min_stay_days')->default(1);
            $table->unsignedInteger('max_stay_days')->default(30);
            $table->unsignedInteger('advance_booking_days')->default(90);
            $table->unsignedInteger('maintenance_days')->default(1);
            $table->string('status', 30)->default('draft');
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
        });

        $schema->create('property_images', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('property_id');
            $table->string('file_path', 500);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        $schema->create('property_rates', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('property_id');
            $table->string('label', 100);
            $table->decimal('amount', 10, 2);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        $schema->create('property_payment_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('property_id')->unique();
            $table->boolean('use_global')->default(true);
            $table->string('account_name', 255)->nullable();
            $table->text('account_number_enc')->nullable();
            $table->string('bank_branch', 255)->nullable();
            $table->string('ifsc', 11)->nullable();
            $table->string('upi_id', 100)->nullable();
            $table->string('upi_number', 20)->nullable();
            $table->string('upi_qr_path', 255)->nullable();
            $table->timestamps();
        });

        $schema->create('property_blackouts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('property_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 500);
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });

        $schema->create('bookings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('reference', 32)->unique();
            $table->unsignedInteger('property_id');
            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedInteger('nights');
            $table->decimal('price_per_day', 10, 2);
            $table->decimal('total_amount', 12, 2);
            $table->decimal('advance_amount', 12, 2)->nullable();
            $table->decimal('balance_amount', 12, 2)->nullable();
            $table->string('guest_name', 255);
            $table->string('phone', 30);
            $table->string('email', 255);
            $table->string('purpose', 500)->nullable();
            $table->unsignedInteger('guests_count')->default(1);
            $table->string('status', 30)->default('pending_payment');
            $table->boolean('is_test')->default(false);
            $table->string('payment_method', 50)->nullable()->default('offline');
            $table->string('payment_reference', 100)->nullable();
            $table->string('payment_proof_path', 500)->nullable();
            $table->dateTime('payment_proof_deleted_at')->nullable();
            $table->string('id_proof_path', 500)->nullable();
            $table->dateTime('id_proof_deleted_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->string('cancelled_reason', 500)->nullable();
            $table->unsignedInteger('cancelled_by')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->text('refund_note')->nullable();
            $table->unsignedInteger('verified_by')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->dateTime('balance_due_at')->nullable();
            $table->timestamps();
        });

        $schema->create('booking_otps', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 255);
            $table->string('code_hash', 255);
            $table->dateTime('expires_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('consumed_at')->nullable();
            $table->string('ip', 45);
            $table->timestamp('created_at')->nullable();
        });

        $schema->create('rate_limits', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 191);
            $table->unsignedInteger('window_start');
            $table->unsignedInteger('hits')->default(0);
            $table->unique(['key', 'window_start'], 'uniq_rate_limits_key_window');
        });

        $schema->create('booking_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('booking_id');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->unsignedInteger('actor_user_id')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $schema->create('module_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        $schema->create('settings_audit', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 100);
            $table->unsignedInteger('actor_user_id')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->string('action', 20);
        });
    }

    private function seedUsersAndSettings(): void
    {
        $this->superAdmin = User::create([
            'username' => 'superadmin',
            'email' => 'superadmin@dotk.gov.in',
            'password' => 'Secret123!',
            'full_name' => 'Super Admin',
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'username' => 'adminuser',
            'email' => 'admin@dotk.gov.in',
            'password' => 'Secret123!',
            'full_name' => 'Regular Admin',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->editor = User::create([
            'username' => 'editoruser',
            'email' => 'editor@dotk.gov.in',
            'password' => 'Secret123!',
            'full_name' => 'Editor User',
            'role' => User::ROLE_EDITOR,
            'is_active' => true,
        ]);

        foreach (ModuleSetting::DEFAULTS as $key => $value) {
            ModuleSetting::create([
                'key' => $key,
                'value' => $value,
                'is_secret' => in_array($key, ModuleSetting::SECRET_KEYS, true),
            ]);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
