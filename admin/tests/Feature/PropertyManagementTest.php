<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyImage;
use App\Services\PrivateStorage;
use Slim\Psr7\UploadedFile;

final class PropertyManagementTest extends BookingAppTestCase
{
    public function testPropertyTwigPagesRenderCleanly(): void
    {
        $this->assertSame(200, $this->request('GET', '/properties')->getStatusCode());
        $this->assertSame(200, $this->request('GET', '/properties/create')->getStatusCode());
        $this->assertSame(200, $this->request('GET', '/properties/1/edit')->getStatusCode());
    }

    public function testUnauthenticatedAndEditorAccessRejected(): void
    {
        $this->assertSame(401, $this->request('GET', '/api/properties')->getStatusCode());
        $this->assertSame(403, $this->request('GET', '/api/properties', $this->editor)->getStatusCode());
        $this->assertSame(403, $this->request('POST', '/api/properties', $this->editor, [])->getStatusCode());
    }

    public function testAdminCanCrudPropertyToggleStatusUploadGalleryAndManageBlackouts(): void
    {
        // Create
        $createRes = $this->request('POST', '/api/properties', $this->admin, [
            'title' => 'Chinar Heritage Hall',
            'type' => 'marriage_hall',
            'district' => 'Srinagar',
            'address' => 'Residency Road, Srinagar',
            'price_per_day' => 25000,
            'advance_amount' => 5000,
            'capacity' => 300,
            'rates' => [
                ['label' => 'Members', 'amount' => 25000],
                ['label' => 'Non members', 'amount' => 30000],
            ],
            'amenities' => 'Parking, Heating, Generator',
            'min_stay_days' => 1,
            'max_stay_days' => 5,
            'advance_booking_days' => 120,
            'maintenance_days' => 1,
            'status' => 'draft',
        ]);
        $this->assertSame(201, $createRes->getStatusCode());
        $created = $this->decodeJson($createRes)['property'];
        $propertyId = $created['id'];
        $this->assertSame('chinar-heritage-hall', $created['slug']);
        $this->assertSame(['Parking', 'Heating', 'Generator'], $created['amenities']);

        // Toggle draft -> published
        $toggleRes = $this->request('POST', "/api/properties/{$propertyId}/toggle-status", $this->admin);
        $this->assertSame(200, $toggleRes->getStatusCode());
        $this->assertSame('published', $this->decodeJson($toggleRes)['status']);

        // Upload valid 1x1 PNG
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );
        $tmpPng = tempnam($this->tempBasePath, 'img_');
        file_put_contents($tmpPng, $pngBytes);
        $uploadedPng = new UploadedFile($tmpPng, 'hall.png', 'image/png', strlen($pngBytes), UPLOAD_ERR_OK);

        $imgRes = $this->request('POST', "/api/properties/{$propertyId}/images", $this->admin, null, [
            'image' => $uploadedPng,
        ]);
        $this->assertSame(201, $imgRes->getStatusCode());
        $imgData = $this->decodeJson($imgRes)['image'];
        $this->assertStringStartsWith('/pub/properties/property_', $imgData['file_path']);
        $this->assertFileExists($this->tempBasePath . $imgData['file_path']);

        // Reject PHP disguised as JPG
        $tmpPhp = tempnam($this->tempBasePath, 'php_');
        file_put_contents($tmpPhp, '<?php echo "bad"; ?>');
        $fakeJpg = new UploadedFile($tmpPhp, 'evil.jpg', 'image/jpeg', 20, UPLOAD_ERR_OK);
        $badImgRes = $this->request('POST', "/api/properties/{$propertyId}/images", $this->admin, null, [
            'image' => $fakeJpg,
        ]);
        $this->assertSame(400, $badImgRes->getStatusCode());

        // Add blackout
        $boRes = $this->request('POST', "/api/properties/{$propertyId}/blackouts", $this->admin, [
            'start_date' => '2027-01-10',
            'end_date' => '2027-01-15',
            'reason' => 'Annual roof repair',
        ]);
        $this->assertSame(201, $boRes->getStatusCode());
        $blackoutId = $this->decodeJson($boRes)['blackout']['id'];

        // Reject invalid blackout range
        $badBo = $this->request('POST', "/api/properties/{$propertyId}/blackouts", $this->admin, [
            'start_date' => '2027-02-10',
            'end_date' => '2027-02-05',
            'reason' => 'Invalid range',
        ]);
        $this->assertSame(400, $badBo->getStatusCode());

        // Update blackout
        $updBo = $this->request('PUT', "/api/properties/{$propertyId}/blackouts/{$blackoutId}", $this->admin, [
            'start_date' => '2027-01-11',
            'end_date' => '2027-01-16',
            'reason' => 'Extended repair',
        ]);
        $this->assertSame(200, $updBo->getStatusCode());

        // Delete blackout
        $delBo = $this->request('DELETE', "/api/properties/{$propertyId}/blackouts/{$blackoutId}", $this->admin);
        $this->assertSame(200, $delBo->getStatusCode());

        // Delete property removes gallery file from disk too
        $delProp = $this->request('DELETE', "/api/properties/{$propertyId}", $this->admin);
        $this->assertSame(200, $delProp->getStatusCode());
        $this->assertNull(Property::find($propertyId));
        $this->assertSame(0, PropertyImage::where('property_id', $propertyId)->count());
        $this->assertFileDoesNotExist($this->tempBasePath . $imgData['file_path']);
    }

    public function testGalleryUploadOverPostMaxSizeReturns413(): void
    {
        $createRes = $this->request('POST', '/api/properties', $this->admin, [
            'title' => 'Dal Lake Hut',
            'type' => 'tourist_hut',
            'district' => 'Srinagar',
            'address' => 'Boulevard Road, Srinagar',
            'price_per_day' => 4500,
            'advance_amount' => 1500,
            'rates' => [
                ['label' => 'Members', 'amount' => 4500],
                ['label' => 'Non members', 'amount' => 5000],
            ],
        ]);
        $this->assertSame(201, $createRes->getStatusCode());
        $propertyId = $this->decodeJson($createRes)['property']['id'];

        $postMax = (new PrivateStorage($this->tempBasePath . '/private'))->iniBytes('post_max_size');
        $this->assertGreaterThan(0, $postMax, 'Expected non-zero PHP post_max_size in test runtime');

        // Simulate PHP discarding $_FILES when Content-Length exceeds post_max_size.
        $res = $this->request(
            'POST',
            "/api/properties/{$propertyId}/images",
            $this->admin,
            null,
            [],
            ['Content-Length' => (string) ($postMax + 1024)]
        );

        $this->assertSame(413, $res->getStatusCode());
        $data = $this->decodeJson($res);
        $this->assertArrayHasKey('error', $data);
        $this->assertStringContainsString('Upload too large', $data['error']);
    }
}
