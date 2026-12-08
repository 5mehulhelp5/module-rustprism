<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Image;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Image;
use Magento\Framework\Interception\ConfigInterface as InterceptionConfig;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Image\Gate;
use Storeframe\Rustprism\Model\Readiness;

/**
 * When the program may draw resized pictures: the setting, where media files live, plugins on the image
 * object and the binary, how little is looked at while the setting is off, and that the configured
 * image adapter is not asked for.
 */
class GateTest extends TestCase
{
    /**
     * @var string|null what the binary check answers
     */
    private ?string $binaryProblem = null;

    /**
     * @var string|null what the storage check answers
     */
    private ?string $storageProblem = null;

    /**
     * @var \Throwable|null thrown by the storage check
     */
    private ?\Throwable $storageError = null;

    /**
     * @var string[] what was asked, in order
     */
    private array $asked = [];

    /**
     * @param bool $enabled
     * @param string[] $hooked the types the interception configuration knows plugins for
     * @return Gate
     */
    private function gate(bool $enabled = true, array $hooked = []): Gate
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(function ($path) use ($enabled): bool {
            $this->asked[] = 'setting ' . $path;
            return $enabled;
        });
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('storageProblem')->willReturnCallback(function (): ?string {
            $this->asked[] = 'storage';
            if ($this->storageError !== null) {
                throw $this->storageError;
            }
            return $this->storageProblem;
        });
        $readiness->method('binaryProblem')->willReturnCallback(function (): ?string {
            $this->asked[] = 'binary';
            return $this->binaryProblem;
        });
        $interception = $this->createStub(InterceptionConfig::class);
        $interception->method('hasPlugins')->willReturnCallback(function ($type) use ($hooked): bool {
            $this->asked[] = 'plugins of ' . $type;
            return in_array($type, $hooked, true);
        });
        return new Gate($scopeConfig, $readiness, $interception);
    }

    public function testReadyWhenSwitchedOnWithLocalFilesNoImagePluginAndAHealthyBinary(): void
    {
        $gate = $this->gate();

        $this->assertTrue($gate->enabled());
        $this->assertNull($gate->problem());
        $this->assertTrue($gate->ready());
        $this->assertSame(
            ['setting rustprism/resize/enabled', 'storage', 'plugins of ' . Image::class, 'binary'],
            array_slice($this->asked, 0, 4),
            'the binary, whose check costs the most, is asked last'
        );
    }

    public function testWhileSwitchedOffOnlyTheSettingIsRead(): void
    {
        $gate = $this->gate(enabled: false);

        $this->assertFalse($gate->ready());
        $this->assertFalse($gate->ready());
        $this->assertSame(['setting rustprism/resize/enabled', 'setting rustprism/resize/enabled'], $this->asked);
    }

    public function testASettingThatCannotBeReadIsOff(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willThrowException(new \RuntimeException('no configuration yet'));
        $gate = new Gate(
            $scopeConfig,
            $this->createStub(Readiness::class),
            $this->createStub(InterceptionConfig::class)
        );

        $this->assertFalse($gate->enabled());
        $this->assertFalse($gate->ready());
    }

    public function testTheChecksAreDoneOncePerProcessAndTheSettingIsReadEveryTime(): void
    {
        $gate = $this->gate();

        $this->assertTrue($gate->ready());
        $this->assertTrue($gate->ready());
        $this->assertTrue($gate->ready());

        $this->assertSame(
            ['setting rustprism/resize/enabled' => 3, 'storage' => 1, 'plugins of ' . Image::class => 1,
                'binary' => 1],
            array_count_values($this->asked)
        );
    }

    public function testMediaThatIsNotOnTheLocalDiskMeansNotReadyAndTheBinaryIsNotTouched(): void
    {
        $this->storageProblem = 'media files are kept in the database';
        $gate = $this->gate();

        $this->assertSame('media files are kept in the database', $gate->problem());
        $this->assertFalse($gate->ready());
        $this->assertNotContains('binary', $this->asked);
    }

    public function testTheConfiguredImageAdapterPlaysNoPart(): void
    {
        $constructor = (new \ReflectionClass(Gate::class))->getConstructor();
        $types = array_map(
            static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            $constructor->getParameters()
        );

        $this->assertSame(
            [ScopeConfigInterface::class, Readiness::class, InterceptionConfig::class],
            $types,
            'the gate is given nothing that knows the image adapter'
        );
        $this->assertFalse(method_exists(Gate::class, 'adapterProblem'));
    }

    public function testAPluginOfAnyModuleOnTheImageObjectMeansNotReady(): void
    {
        $gate = $this->gate(hooked: [Image::class]);

        $this->assertSame('another module has a plugin on the image object', $gate->imageHookProblem());
        $this->assertSame($gate->imageHookProblem(), $gate->problem());
        $this->assertFalse($gate->ready());
        $this->assertNotContains('binary', $this->asked, 'the cheaper checks come first');
    }

    public function testPluginsOnOtherTypesDoNotMatter(): void
    {
        $gate = $this->gate(hooked: [Image\Adapter\AbstractAdapter::class, Image\Factory::class]);

        $this->assertNull($gate->imageHookProblem());
        $this->assertTrue($gate->ready());
    }

    public function testABinaryProblemMeansNotReady(): void
    {
        $this->binaryProblem = 'binary sha256 differs from bin/rustprism-x86_64.sha256';
        $gate = $this->gate();

        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $gate->problem());
        $this->assertFalse($gate->ready());
    }

    public function testACheckThatThrowsIsANoAndIsDoneAgainTheNextTime(): void
    {
        $gate = $this->gate();
        foreach ([new \Error('Call to undefined function proc_open()'), new \RuntimeException('no')] as $error) {
            $this->storageError = $error;

            $this->assertFalse($gate->ready());
        }
        $this->storageError = null;

        $this->assertTrue($gate->ready());
    }
}
