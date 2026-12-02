<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BookingSettingsController;
use App\Controllers\PropertyController;
use App\Models\ModuleSetting;
use App\Models\User;
use App\Services\JwtService;
use App\Services\Mailer;
use App\Services\PrivateStorage;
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
        array $headers = []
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
        $container->set('view', Twig::create(__DIR__ . '/../../templates', ['cache' => false]));
        $container->set(SettingsCrypto::class, $this->crypto);
        $container->set(PrivateStorage::class, new PrivateStorage($this->tempBasePath . '/private'));
        $container->set(Mailer::class, new Mailer($this->crypto, $logger, null, 'testing'));

        $container->set(
            PropertyController::class,
            new PropertyController($this->tempBasePath, $container->get(PrivateStorage::class))
        );
        $container->set(
            BookingSettingsController::class,
            new BookingSettingsController(
                $this->crypto,
                $container->get(Mailer::class),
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
            $table->string('guest_name', 255);
            $table->string('phone', 30);
            $table->string('email', 255);
            $table->string('purpose', 500)->nullable();
            $table->unsignedInteger('guests_count')->default(1);
            $table->string('status', 30)->default('pending_payment');
            $table->timestamps();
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
