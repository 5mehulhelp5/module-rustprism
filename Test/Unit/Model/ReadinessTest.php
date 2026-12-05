<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Filesystem\Driver\Http;
use Magento\Framework\Filesystem\DriverInterface;
use Magento\Framework\Image;
use Magento\Framework\Image\Adapter\ConfigInterface;
use Magento\Framework\Interception\ConfigInterface as InterceptionConfig;
use Magento\MediaStorage\Helper\File\Storage\Database;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Test\Unit\Fixture\File\Interceptor;

/**
 * When the program may draw: the setting, the binary, where media files live and which adapter draws.
 */
class ReadinessTest extends TestCase
{
    /**
     * @var string|null what the binary check answers
     */
    private ?string $binaryProblem = null;

    /**
     * @var string[] the types the interception configuration was asked about
     */
    private array $hookAsked = [];

    /**
     * @var int how often the binary was checked
     */
    private int $binaryChecks = 0;

    /**
     * @param array<string, mixed> $config
     * @param bool $database
     * @param DriverInterface|null $driver
     * @param string $adapterAlias
     * @param string[] $hooked the types the interception configuration knows plugins for
     * @return Readiness
     */
    private function readiness(
        array $config = ['rustprism/resize/enabled' => '1'],
        bool $database = false,
        ?DriverInterface $driver = null,
        string $adapterAlias = 'GD2',
        array $hooked = []
    ): Readiness {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(static fn ($path) => !empty($config[$path]));
        $scopeConfig->method('getValue')->willReturnCallback(static fn ($path) => $config[$path] ?? null);
        $binary = $this->createStub(Binary::class);
        $binary->method('problem')->willReturnCallback(function (): ?string {
            $this->binaryChecks++;
            return $this->binaryProblem;
        });
        $media = $this->createStub(WriteInterface::class);
        $media->method('getDriver')->willReturn($driver ?? new File());
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturnCallback(
            fn ($code) => $code === DirectoryList::MEDIA ? $media : $this->createStub(WriteInterface::class)
        );
        $databaseHelper = $this->createStub(Database::class);
        $databaseHelper->method('checkDbUsage')->willReturn($database);
        $adapterConfig = $this->createStub(ConfigInterface::class);
        $adapterConfig->method('getAdapterAlias')->willReturn($adapterAlias);
        $interception = $this->createStub(InterceptionConfig::class);
        $interception->method('hasPlugins')->willReturnCallback(function ($type) use ($hooked): bool {
            $this->hookAsked[] = $type;
            return in_array($type, $hooked, true);
        });
        return new Readiness($scopeConfig, $binary, $filesystem, $databaseHelper, $adapterConfig, $interception);
    }

    public function testReadyWhenSwitchedOnWithAHealthyBinaryOnLocalFilesAndTheGdAdapter(): void
    {
        $readiness = $this->readiness();

        $this->assertTrue($readiness->enabled());
        $this->assertNull($readiness->binaryProblem());
        $this->assertNull($readiness->storageProblem());
        $this->assertNull($readiness->adapterProblem());
        $this->assertNull($readiness->imageHookProblem());
        $this->assertTrue($readiness->ready());
        $this->assertSame([Image::class], array_values(array_unique($this->hookAsked)));
    }

    public function testAPluginOfAnyModuleOnTheImageObjectMeansNotReady(): void
    {
        $readiness = $this->readiness(hooked: [Image::class]);

        $this->assertSame('another module hooks the image object: core draws', $readiness->imageHookProblem());
        $this->assertFalse($readiness->ready());
        $this->assertSame(0, $this->binaryChecks, 'the cheaper checks come first');
    }

    public function testPluginsOnOtherTypesDoNotMatter(): void
    {
        $readiness = $this->readiness(hooked: [Image\Adapter\AbstractAdapter::class, Image\Factory::class]);

        $this->assertNull($readiness->imageHookProblem());
        $this->assertTrue($readiness->ready());
    }

    public function testSwitchedOffMeansNotReadyAndTheBinaryIsNotTouched(): void
    {
        $readiness = $this->readiness([]);

        $this->assertFalse($readiness->enabled());
        $this->assertFalse($readiness->ready());
        $this->assertSame(0, $this->binaryChecks);
    }

    public function testTheBinaryIsAskedEveryTimeSoAChangedFileIsSeen(): void
    {
        $readiness = $this->readiness();

        $this->assertTrue($readiness->ready());
        $this->binaryProblem = 'binary sha256 differs from bin/rustprism-x86_64.sha256';

        $this->assertFalse($readiness->ready());
        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $readiness->binaryProblem());
        $this->assertSame(3, $this->binaryChecks);
    }

    public function testABinaryProblemMeansNotReady(): void
    {
        $this->binaryProblem = 'binary missing: /module/bin/rustprism-x86_64';
        $readiness = $this->readiness();

        $this->assertFalse($readiness->ready());
        $this->assertSame('binary missing: /module/bin/rustprism-x86_64', $readiness->binaryProblem());
    }

    public function testDatabaseMediaStorageMeansNotReady(): void
    {
        $readiness = $this->readiness(database: true);

        $this->assertSame('media files are kept in the database', $readiness->storageProblem());
        $this->assertFalse($readiness->ready());
        $this->assertSame(0, $this->binaryChecks, 'the cheaper checks come first');
    }

    public function testAMediaDirectoryThatIsNotOnThePlainFileDriverMeansNotReady(): void
    {
        $remote = $this->readiness(driver: $this->createStub(DriverInterface::class));
        $this->assertStringStartsWith(
            'the media directory is not on the local file system',
            (string) $remote->storageProblem()
        );
        $this->assertFalse($remote->ready());

        $subclass = $this->readiness(driver: new Http());
        $this->assertNotNull($subclass->storageProblem(), 'a driver that only extends the file driver');
        $this->assertFalse($subclass->ready());
    }

    public function testAnInterceptedFileDriverIsStillThePlainFileDriver(): void
    {
        $readiness = $this->readiness(driver: new Interceptor());

        $this->assertNull($readiness->storageProblem());
    }

    public function testAnotherImageAdapterMeansNotReady(): void
    {
        $readiness = $this->readiness(adapterAlias: 'IMAGEMAGICK');

        $this->assertSame('the configured image adapter is "IMAGEMAGICK", not GD2', $readiness->adapterProblem());
        $this->assertFalse($readiness->ready());
    }

    public function testTheThreadCountIsZeroForAllCoresUnlessSet(): void
    {
        $this->assertSame(0, $this->readiness()->threads());
        $this->assertSame(0, $this->readiness(['rustprism/resize/threads' => '-2'])->threads());
        $this->assertSame(0, $this->readiness(['rustprism/resize/threads' => 'many'])->threads());
        $this->assertSame(4, $this->readiness(['rustprism/resize/threads' => '4'])->threads());
    }
}
