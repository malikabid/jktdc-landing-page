<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ModuleSetting;

final class DevModeBannerTextTest extends BookingAppTestCase
{
    private const DEFAULT_TEXT = 'DEV MODE IS ON. Bookings and payments made on this site are NOT VALID.';

    private function save(string $text): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'offline_payment_enabled' => false,
            'dev_mode_banner_text' => $text,
        ]);
    }

    public function testPublicConfigReturnsDefaultBannerText(): void
    {
        $cfg = $this->decodeJson($this->request('GET', '/api/public/booking-config'));
        $this->assertSame(self::DEFAULT_TEXT, $cfg['dev_mode_banner_text']);
    }

    public function testSuperAdminCanChangeBannerTextAndPublicConfigReturnsIt(): void
    {
        $res = $this->save('Test booking site: no payments taken.');
        $this->assertSame(200, $res->getStatusCode());

        $cfg = $this->decodeJson($this->request('GET', '/api/public/booking-config'));
        $this->assertSame('Test booking site: no payments taken.', $cfg['dev_mode_banner_text']);
    }

    public function testEmptyBannerTextIsRejected(): void
    {
        $res = $this->save('   ');
        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame(self::DEFAULT_TEXT, ModuleSetting::getValue(ModuleSetting::KEY_DEV_MODE_BANNER_TEXT));
    }

    public function testBannerTextOver200CharactersIsRejected(): void
    {
        $res = $this->save(str_repeat('a', 201));
        $this->assertSame(422, $res->getStatusCode());
    }

    public function testBannerTextAt200CharactersIsAccepted(): void
    {
        $this->assertSame(200, $this->save(str_repeat('a', 200))->getStatusCode());
    }

    public function testBannerTextWithHtmlIsRejected(): void
    {
        $res = $this->save('<b>Dev</b> mode');
        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame(self::DEFAULT_TEXT, ModuleSetting::getValue(ModuleSetting::KEY_DEV_MODE_BANNER_TEXT));
    }
}
