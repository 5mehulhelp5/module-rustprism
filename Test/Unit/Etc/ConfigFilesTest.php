<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Etc;

use Magento\Framework\Image\Factory as FrameworkFactory;
use Magento\MediaStorage\Service\ImageResize;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Console\Command\Status;
use Storeframe\Rustprism\Model\Image\Factory;
use Storeframe\Rustprism\Plugin\FlushBatch;

/**
 * The module's configuration files: what is wired where, and the defaults.
 */
class ConfigFilesTest extends TestCase
{
    private function xml(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/' . $file);
        $this->assertNotFalse($xml, $file);
        return $xml;
    }

    public function testOnlyTheResizeServiceGetsTheFactoryAndThePlugin(): void
    {
        $di = $this->xml('etc/di.xml');

        $types = $di->xpath('/config/type[arguments/argument[@name="imageFactory"]]');
        $this->assertCount(1, $types);
        $this->assertSame(ImageResize::class, (string) $types[0]['name']);
        $this->assertSame(Factory::class, (string) $types[0]->arguments->argument);
        $this->assertSame('object', (string) $types[0]->arguments->argument->attributes('xsi', true)['type']);
        $this->assertSame(FlushBatch::class, (string) $types[0]->plugin['type']);
        $this->assertSame(
            [],
            $di->xpath('/config/preference[not(starts-with(@for, "Storeframe\\Rustprism\\"))]'),
            'the image factory is not replaced for anyone else, and no class of another module is'
        );
        $this->assertCount(1, $di->xpath('//plugin'));
        $this->assertTrue(is_subclass_of(Factory::class, FrameworkFactory::class));
    }

    public function testThePluginMethodsMatchTheServiceMethods(): void
    {
        foreach (['resizeFromImageName', 'resizeFromThemes'] as $method) {
            $service = new \ReflectionMethod(ImageResize::class, $method);
            $plugin = new \ReflectionMethod(FlushBatch::class, 'around' . ucfirst($method));
            $this->assertTrue($service->isPublic());
            $this->assertSame(
                array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $service->getParameters()),
                array_map(
                    static fn (\ReflectionParameter $p): string => $p->getName(),
                    array_slice($plugin->getParameters(), 2)
                )
            );
        }
    }

    public function testTheStatusCommandIsRegistered(): void
    {
        $items = $this->xml('etc/di.xml')->xpath('//argument[@name="commands"]/item');

        $this->assertCount(2, $items);
        $this->assertSame(Status::class, (string) $items[0]);
    }

    public function testTheSwitchIsOffByDefaultAndThreadsMeanAllCores(): void
    {
        $config = $this->xml('etc/config.xml');

        $this->assertSame('0', (string) $config->default->rustprism->resize->enabled);
        $this->assertSame('0', (string) $config->default->rustprism->resize->threads);
    }

    public function testTheAdminFieldsUseTheSettingsPaths(): void
    {
        $paths = array_map('strval', $this->xml('etc/adminhtml/system.xml')->xpath('//field/config_path'));

        $this->assertSame(['rustprism/resize/enabled', 'rustprism/resize/threads'], array_slice($paths, 0, 2));
    }

    public function testTheModuleLoadsAfterTheModulesItWires(): void
    {
        $module = $this->xml('etc/module.xml');

        $this->assertSame('Storeframe_Rustprism', (string) $module->module['name']);
        $this->assertSame(
            ['Magento_MediaStorage', 'Magento_Catalog', 'Magento_Cron', 'Magento_Store', 'Magento_Theme'],
            array_map(static fn ($m): string => (string) $m['name'], $module->xpath('//sequence/module'))
        );
    }

    public function testThePackageLeavesTheSourceOfTheProgramOut(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);

        $this->assertSame('storeframe/module-rustprism', $composer['name']);
        $this->assertSame('magento2-module', $composer['type']);
        $this->assertSame(['/rust', '/Test/golden'], $composer['archive']['exclude']);
        $this->assertSame(['Storeframe\\Rustprism\\' => ''], $composer['autoload']['psr-4']);
    }
}
