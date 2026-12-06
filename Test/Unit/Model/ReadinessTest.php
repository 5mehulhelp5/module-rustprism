<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Filesystem\Driver\Http;
use Magento\Framework\Filesystem\Driver\Zlib;
use Magento\Framework\Filesystem\DriverInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Test\Unit\Fixture\File\Interceptor;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * What the module needs from the shop: local media files and a usable binary.
 */
class ReadinessTest extends TestCase
{
    /**
     * @var int how often the binary was asked
     */
    private int $asked = 0;

    /**
     * @param DriverInterface|null $driver the driver of the media directory; the plain file driver for null
     * @param array<string, mixed> $settings
     * @param string|null $binaryProblem
     * @return Readiness
     */
    private function readiness(
        ?DriverInterface $driver = null,
        array $settings = [],
        ?string $binaryProblem = null
    ): Readiness {
        $binary = $this->createStub(Binary::class);
        $binary->method('problem')->willReturnCallback(function () use ($binaryProblem): ?string {
            $this->asked++;
            return $binaryProblem;
        });
        $media = $this->createStub(WriteInterface::class);
        $media->method('getDriver')->willReturn($driver ?? new File());
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($media);
        return new Readiness(Shop::config($settings), $binary, $filesystem);
    }

    public function testLocalFilesAndAHealthyBinaryAreNoProblem(): void
    {
        $readiness = $this->readiness();

        $this->assertNull($readiness->storageProblem());
        $this->assertNull($readiness->binaryProblem());
    }

    public function testTheBinaryIsAskedForItsProblem(): void
    {
        $readiness = $this->readiness(null, [], 'binary missing: /x');

        $this->assertSame('binary missing: /x', $readiness->binaryProblem());
        $readiness->binaryProblem();
        $this->assertSame(2, $this->asked);
    }

    public function testMediaInTheDatabaseIsAProblem(): void
    {
        $readiness = $this->readiness(null, ['system/media_storage_configuration/media_storage' => '1']);

        $this->assertSame('media files are kept in the database', $readiness->storageProblem());
        $files = $this->readiness(null, ['system/media_storage_configuration/media_storage' => '0']);
        $this->assertNull($files->storageProblem());
    }

    public function testAMediaDirectoryThatIsNotOnThePlainFileDriverIsAProblem(): void
    {
        $remote = $this->createStub(DriverInterface::class);

        $this->assertStringStartsWith(
            'the media directory is not on the local file system (driver ',
            (string) $this->readiness($remote)->storageProblem()
        );
    }

    public function testAnInterceptedFileDriverIsStillThePlainFileDriver(): void
    {
        $this->assertNull($this->readiness(new Interceptor())->storageProblem());
    }

    public function testADriverBuiltOnTheFileDriverIsLocalWhateverItsName(): void
    {
        $preference = new class extends File {
        };
        $intercepted = new class extends Interceptor {
        };

        $this->assertNull($this->readiness($preference)->storageProblem());
        $this->assertNull($this->readiness($intercepted)->storageProblem());
    }

    public function testTheFrameworksFileDriversThatReadFromElsewhereAreNotLocal(): void
    {
        foreach ([new Http(), new Zlib()] as $driver) {
            $this->assertSame(
                'the media directory is not on the local file system (driver ' . get_class($driver) . ')',
                $this->readiness($driver)->storageProblem()
            );
        }
    }

    public function testARemoteStorageDriverIsNotLocalEvenWhenItIsBuiltOnTheFileDriver(): void
    {
        if (!interface_exists(\Magento\RemoteStorage\Driver\RemoteDriverInterface::class)) {
            $this->markTestSkipped('The remote storage module is not installed.');
        }
        $remote = new class extends File implements \Magento\RemoteStorage\Driver\RemoteDriverInterface {
            /**
             * @inheritdoc
             */
            public function test(): void
            {
            }

            /**
             * @inheritdoc
             */
            public function getMetadata(string $path): array
            {
                return [];
            }
        };

        $this->assertStringStartsWith(
            'the media directory is not on the local file system (driver ',
            (string) $this->readiness($remote)->storageProblem()
        );
    }
}
