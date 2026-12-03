<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RateLimiter;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    private Capsule $capsule;
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('rate_limits', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 191);
            $table->unsignedInteger('window_start');
            $table->unsignedInteger('hits')->default(0);
            $table->unique(['key', 'window_start'], 'uniq_rate_limits_key_window');
        });

        $this->limiter = new RateLimiter($this->capsule->getConnection());
    }

    public function testAllowsUpToMaxHitsThenBlocks(): void
    {
        $key = RateLimiter::key('otp_email', 'Guest@Example.com');
        $now = 1700000100;

        for ($i = 1; $i <= RateLimiter::OTP_EMAIL_MAX; $i++) {
            $result = $this->limiter->attempt($key, RateLimiter::OTP_EMAIL_MAX, 3600, $now);
            $this->assertTrue($result['allowed']);
            $this->assertSame(RateLimiter::OTP_EMAIL_MAX - $i, $result['remaining']);
            $this->assertSame(0, $result['retry_after']);
            $this->assertSame($i, $result['hits']);
        }

        $blocked = $this->limiter->attempt($key, RateLimiter::OTP_EMAIL_MAX, 3600, $now);
        $this->assertFalse($blocked['allowed']);
        $this->assertSame(0, $blocked['remaining']);
        $this->assertGreaterThan(0, $blocked['retry_after']);
        $this->assertSame(RateLimiter::OTP_EMAIL_MAX + 1, $blocked['hits']);
    }

    public function testResetsInNextTimeWindow(): void
    {
        $key = RateLimiter::key('booking_create_ip', '203.0.113.10');
        $windowOne = 1700000000;
        $windowTwo = $windowOne + 3600;

        $this->limiter->attempt($key, 2, 3600, $windowOne);
        $this->limiter->attempt($key, 2, 3600, $windowOne + 10);
        $blocked = $this->limiter->attempt($key, 2, 3600, $windowOne + 20);
        $this->assertFalse($blocked['allowed']);

        $nextWindow = $this->limiter->attempt($key, 2, 3600, $windowTwo);
        $this->assertTrue($nextWindow['allowed']);
        $this->assertSame(1, $nextWindow['hits']);
    }

    public function testCheckDoesNotIncrementHits(): void
    {
        $key = RateLimiter::key('lookup_ip', '198.51.100.5');
        $now = 1700000000;

        $initial = $this->limiter->check($key, 2, 3600, $now);
        $this->assertTrue($initial['allowed']);
        $this->assertSame(2, $initial['remaining']);
        $this->assertSame(0, $initial['hits']);

        $this->limiter->attempt($key, 2, 3600, $now);
        $afterOne = $this->limiter->check($key, 2, 3600, $now);
        $this->assertTrue($afterOne['allowed']);
        $this->assertSame(1, $afterOne['remaining']);
        $this->assertSame(1, $afterOne['hits']);
    }

    public function testKeyNormalizesCaseAndHashesPii(): void
    {
        $k1 = RateLimiter::key('otp_email', 'User@Example.COM ');
        $k2 = RateLimiter::key('otp_email', 'user@example.com');

        $this->assertSame($k1, $k2);
        $this->assertStringNotContainsString('user@example.com', $k1);
    }

    public function testPruneDeletesOldWindowsOnly(): void
    {
        $now = 1700100000;
        $oldTime = $now - 100000;

        $this->limiter->attempt('k:old', 5, 3600, $oldTime);
        $this->limiter->attempt('k:new', 5, 3600, $now);

        $deleted = $this->limiter->prune(86400, $now);
        $this->assertSame(1, $deleted);

        $remainingRows = $this->capsule->getConnection()->table('rate_limits')->count();
        $this->assertSame(1, $remainingRows);
    }
}
