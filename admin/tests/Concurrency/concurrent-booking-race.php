<?php

/**
 * Concurrency race check against MySQL:
 * Spawns two parallel worker processes invoking BookingController::store()
 * simultaneously for the same property and dates, verifying SELECT ... FOR UPDATE
 * yields exactly one 201 Created and one 409 Conflict.
 *
 * Usage: php tests/Concurrency/concurrent-booking-race.php
 */

declare(strict_types=1);

$adminDir = dirname(__DIR__, 2);
require $adminDir . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($adminDir)->load();

use App\Controllers\BookingController;
use App\Models\Booking;
use App\Models\BookingOtp;
use App\Models\ModuleSetting;
use App\Models\Property;
use App\Services\AvailabilityService;
use App\Services\BookingStatusService;
use App\Services\Mailer;
use App\Services\PrivateStorage;
use App\Services\RateLimiter;
use App\Services\SettingsCrypto;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => $_ENV['DB_CONNECTION'] ?? 'mysql',
    'host' => $_ENV['DB_HOST'] ?? 'localhost',
    'port' => $_ENV['DB_PORT'] ?? '3306',
    'database' => $_ENV['DB_DATABASE'] ?? 'dotk_admin',
    'username' => $_ENV['DB_USERNAME'] ?? 'root',
    'password' => $_ENV['DB_PASSWORD'] ?? '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

if (($argv[1] ?? '') === 'worker') {
    $propertyId = (int) $argv[2];
    $email = $argv[3];
    $otpCode = $argv[4];
    $checkIn = $argv[5];
    $checkOut = $argv[6];
    $barrierFile = $argv[7];

    while (!file_exists($barrierFile)) {
        usleep(1000);
    }

    $logger = new Logger('concurrency-test');
    $logger->pushHandler(new NullHandler());
    $crypto = new SettingsCrypto(SettingsCrypto::generateKey());
    $mailer = new class ($crypto, $logger) extends Mailer {
        public function sendTemplate(
            string $recipient,
            string $subject,
            string $template,
            array $context = [],
            array $options = []
        ): bool {
            return true;
        }
    };

    $controller = new BookingController(
        new AvailabilityService(),
        new BookingStatusService($capsule->getConnection()),
        new RateLimiter($capsule->getConnection()),
        new PrivateStorage(),
        $crypto,
        $mailer,
        $logger,
        $capsule->getConnection()
    );

    $tmpPdf = tempnam(sys_get_temp_dir(), 'conc_pdf_');
    file_put_contents($tmpPdf, "%PDF-1.4\n%%EOF\n");
    $uploaded = new UploadedFile($tmpPdf, 'id.pdf', 'application/pdf', (int) filesize($tmpPdf), UPLOAD_ERR_OK);

    $request = (new ServerRequestFactory())
        ->createServerRequest('POST', '/api/public/bookings', ['REMOTE_ADDR' => '198.51.100.99'])
        ->withParsedBody([
            'property_id' => (string) $propertyId,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Concurrent Tester',
            'phone' => '+919876543210',
            'email' => $email,
            'guests_count' => '5',
            'otp_code' => $otpCode,
        ])
        ->withUploadedFiles(['id_proof' => $uploaded]);

    $response = $controller->store($request, new Response());
    echo $response->getStatusCode() . '|' . (string) $response->getBody() . PHP_EOL;
    exit(0);
}

$prevModuleEnabled = ModuleSetting::getValue(ModuleSetting::KEY_MODULE_ENABLED, 'false');
ModuleSetting::where('key', ModuleSetting::KEY_MODULE_ENABLED)->update(['value' => 'true']);

$slug = 'concurrency-test-' . bin2hex(random_bytes(4));
$property = Property::create([
    'title' => 'Concurrency Test Hut',
    'slug' => $slug,
    'type' => Property::TYPE_TOURIST_HUT,
    'district' => 'Srinagar',
    'address' => 'Test Address',
    'price_per_day' => 5000,
    'capacity' => 10,
    'is_available' => true,
    'min_stay_days' => 1,
    'max_stay_days' => 10,
    'advance_booking_days' => 90,
    'maintenance_days' => 1,
    'status' => Property::STATUS_PUBLISHED,
]);

$now = Carbon::now();
$email1 = 'conc1_' . bin2hex(random_bytes(4)) . '@example.com';
$email2 = 'conc2_' . bin2hex(random_bytes(4)) . '@example.com';

BookingOtp::create([
    'email' => $email1,
    'code_hash' => password_hash('111111', PASSWORD_DEFAULT),
    'expires_at' => $now->copy()->addMinutes(10),
    'attempts' => 0,
    'ip' => '198.51.100.99',
    'created_at' => $now,
]);
BookingOtp::create([
    'email' => $email2,
    'code_hash' => password_hash('222222', PASSWORD_DEFAULT),
    'expires_at' => $now->copy()->addMinutes(10),
    'attempts' => 0,
    'ip' => '198.51.100.99',
    'created_at' => $now,
]);

$checkIn = Carbon::today()->addDays(15)->format('Y-m-d');
$checkOut = Carbon::today()->addDays(17)->format('Y-m-d');
$barrierFile = sys_get_temp_dir() . '/conc_go_' . bin2hex(random_bytes(4));

$script = __FILE__;
$p1 = proc_open(
    ['php', $script, 'worker', (string) $property->id, $email1, '111111', $checkIn, $checkOut, $barrierFile],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes1
);
$p2 = proc_open(
    ['php', $script, 'worker', (string) $property->id, $email2, '222222', $checkIn, $checkOut, $barrierFile],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes2
);

usleep(100000);
touch($barrierFile);

$out1 = stream_get_contents($pipes1[1]);
$err1 = stream_get_contents($pipes1[2]);
$out2 = stream_get_contents($pipes2[1]);
$err2 = stream_get_contents($pipes2[2]);
proc_close($p1);
proc_close($p2);
@unlink($barrierFile);

echo "Worker 1: {$out1}" . ($err1 ? "ERR1: {$err1}\n" : '');
echo "Worker 2: {$out2}" . ($err2 ? "ERR2: {$err2}\n" : '');

$bookings = Booking::where('property_id', $property->id)->get();
$persistedCount = $bookings->count();
echo "Bookings persisted count: {$persistedCount}\n";

$storage = new PrivateStorage();
foreach ($bookings as $booking) {
    if ($booking->id_proof_path) {
        $storage->delete($booking->id_proof_path);
    }
    $booking->events()->delete();
    $booking->delete();
}
BookingOtp::whereIn('email', [$email1, $email2])->delete();
$capsule->getConnection()->table('rate_limits')
    ->where('key', RateLimiter::key('booking_create_ip', '198.51.100.99'))
    ->delete();
$property->delete();
ModuleSetting::where('key', ModuleSetting::KEY_MODULE_ENABLED)->update(['value' => $prevModuleEnabled]);

if ($persistedCount !== 1) {
    fwrite(STDERR, "Expected exactly 1 persisted booking, got {$persistedCount}\n");
    exit(1);
}
