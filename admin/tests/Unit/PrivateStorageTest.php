<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PrivateStorage;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\Psr7\UploadedFile;

final class PrivateStorageTest extends TestCase
{
    private string $tempDir;
    private PrivateStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/dotk_private_storage_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0750, true);
        $this->storage = new PrivateStorage($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function testStoresValidPdfWithRandomFilenameAndResolvesSafely(): void
    {
        $tmpFile = tempnam($this->tempDir, 'src_');
        file_put_contents($tmpFile, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
        $size = filesize($tmpFile);

        $uploaded = new UploadedFile($tmpFile, 'Guest Name Aadhaar.pdf', 'application/pdf', $size, UPLOAD_ERR_OK);
        $stored = $this->storage->storeUploadedFile($uploaded, 'id_proof');

        $this->assertStringStartsWith('id_proof/', $stored['relative_path']);
        $this->assertStringEndsWith('.pdf', $stored['relative_path']);
        $this->assertStringNotContainsString('Guest', $stored['relative_path']);
        $this->assertSame('application/pdf', $stored['mime_type']);

        $resolved = $this->storage->resolvePath($stored['relative_path']);
        $this->assertNotNull($resolved);
        $this->assertFileExists($resolved);

        $this->assertTrue($this->storage->delete($stored['relative_path']));
        $this->assertNull($this->storage->resolvePath($stored['relative_path']));
    }

    public function testRejectsPhpPayloadDisguisedAsPdf(): void
    {
        $tmpFile = tempnam($this->tempDir, 'fake_');
        file_put_contents($tmpFile, "<?php echo 'pwned'; ?>");
        $size = filesize($tmpFile);

        $uploaded = new UploadedFile($tmpFile, 'fake.pdf', 'application/pdf', $size, UPLOAD_ERR_OK);

        $this->expectException(RuntimeException::class);
        $this->storage->storeUploadedFile($uploaded, 'id_proof');
    }

    public function testRejectsPathTraversalOnResolve(): void
    {
        $this->assertNull($this->storage->resolvePath('../composer.json'));
        $this->assertNull($this->storage->resolvePath('..\\composer.json'));
        $this->assertNull($this->storage->resolvePath(''));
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
