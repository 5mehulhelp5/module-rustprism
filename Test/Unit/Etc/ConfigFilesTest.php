<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Config\Source\Formats;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Image\Factory;
use Storeframe\Rustprism\Model\Image\Gate;
use Storeframe\Rustprism\Plugin\FlushBatch;

/**
 * The module's configuration files: settings that are on (all but width and height), no table, no
 * observer, the one argument and the one plugin on the resize service, and what pages load while page
 * output is on.
 */
class ConfigFilesTest extends TestCase
{
    private function file(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
    }

    private function xml(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_string($this->file($file));
        $this->assertNotFalse($xml, $file);
        return $xml;
    }

    public function testThereAreExactlyNineSettingsAndAllButDimensionsAreOnByDefault(): void
    {
        $defaults = $this->xml('etc/config.xml')->default->rustprism;
        $paths = [];
        foreach ($defaults->children() as $group) {
            foreach ($group->children() as $field) {
                $paths['rustprism/' . $group->getName() . '/' . $field->getName()] = (string) $field;
            }
        }

        $this->assertSame([
            Gate::XML_PATH_ENABLED => '1',
            Settings::XML_PATH_ENABLED => '1',
            Settings::XML_PATH_FORMATS => 'avif,webp',
            Settings::XML_PATH_OUTPUT_ENABLED => '1',
            Settings::XML_PATH_BACKGROUNDS => '1',
            Settings::XML_PATH_LAZY => '1',
            Settings::XML_PATH_PRIORITY => '1',
            Settings::XML_PATH_GALLERY => '1',
            Settings::XML_PATH_DIMENSIONS => '0',
        ], $paths);
    }

    public function testEverySettingHasItsAdminFieldAndThereIsNoOther(): void
    {
        $fields = [];
        foreach ($this->xml('etc/adminhtml/system.xml')->xpath('//field') as $field) {
            $fields[(string) $field->config_path] = [(string) $field['showInDefault'], (string) $field['showInWebsite'],
                (string) $field['showInStore']];
        }

        $this->assertSame([
            Settings::XML_PATH_ENABLED => ['1', '0', '0'],
            Settings::XML_PATH_FORMATS => ['1', '0', '0'],
            Settings::XML_PATH_OUTPUT_ENABLED => ['1', '1', '1'],
            Settings::XML_PATH_BACKGROUNDS => ['1', '1', '1'],
            Settings::XML_PATH_LAZY => ['1', '1', '1'],
            Settings::XML_PATH_PRIORITY => ['1', '1', '1'],
            Settings::XML_PATH_GALLERY => ['1', '1', '1'],
            Settings::XML_PATH_DIMENSIONS => ['1', '1', '1'],
            Gate::XML_PATH_ENABLED => ['1', '0', '0'],
        ], $fields, 'making copies and resizing are set shop-wide, page output per website or store');
        $this->assertStringContainsString(
            '<source_model>' . Formats::class . '</source_model>',
            $this->file('etc/adminhtml/system.xml')
        );
    }

    public function testTheResizeSettingHasAGroupOfItsOwn(): void
    {
        $groups = [];
        foreach ($this->xml('etc/adminhtml/system.xml')->xpath('//group') as $group) {
            $paths = [];
            foreach ($group->field as $field) {
                $paths[] = (string) $field->config_path;
            }
            $groups[(string) $group->label] = $paths;
        }

        $this->assertSame(['Rustprism', 'Catalog resize'], array_keys($groups));
        $this->assertSame([Gate::XML_PATH_ENABLED], $groups['Catalog resize']);
        $group = $this->xml('etc/adminhtml/system.xml')->xpath('//group[@id="rustprism_resize"]')[0];
        $this->assertSame(
            ['1', '0', '0'],
            [(string) $group['showInDefault'], (string) $group['showInWebsite'], (string) $group['showInStore']]
        );
        $this->assertSame(
            (string) $group->field->source_model,
            'Magento\\Config\\Model\\Config\\Source\\Yesno'
        );
    }

    public function testTheResizeServiceGetsOneArgumentAndOnePluginAndNothingElseIsTouched(): void
    {
        $di = $this->xml('etc/di.xml');
        $touched = [];
        foreach ($di->type as $type) {
            $name = (string) $type['name'];
            if (!str_starts_with($name, 'Storeframe\\Rustprism\\')) {
                $touched[] = $name;
            }
        }
        $service = $di->xpath('//type[@name="Magento\\MediaStorage\\Service\\ImageResize"]')[0];
        $arguments = [];
        foreach ($service->arguments->argument as $argument) {
            $arguments[(string) $argument['name']] = (string) $argument;
        }
        $plugins = [];
        foreach ($di->xpath('//plugin') as $plugin) {
            $plugins[(string) $plugin['name']] = (string) $plugin['type'];
        }

        $this->assertSame(
            ['Magento\\MediaStorage\\Service\\ImageResize', 'Magento\\Framework\\Console\\CommandListInterface'],
            $touched
        );
        $this->assertSame(['imageFactory' => Factory::class], $arguments);
        $this->assertSame(['storeframeRustprismFlushBatch' => FlushBatch::class], $plugins);
        $this->assertTrue(method_exists(FlushBatch::class, 'aroundResizeFromThemes'));
        $this->assertTrue(method_exists(FlushBatch::class, 'aroundResizeFromImageName'));
        $this->assertTrue(is_subclass_of(Factory::class, \Magento\Framework\Image\Factory::class));
    }

    public function testThereIsNoTableNoObserverNoPreferenceAndNoNewCron(): void
    {
        $module = dirname(__DIR__, 3);

        $this->assertFileDoesNotExist($module . '/etc/db_schema.xml');
        $this->assertFileDoesNotExist($module . '/etc/db_schema_whitelist.json');
        $this->assertFileDoesNotExist($module . '/etc/events.xml');
        $this->assertDirectoryDoesNotExist($module . '/Setup');
        $this->assertSame([], $this->xml('etc/di.xml')->xpath('//preference'));
        $jobs = [];
        foreach ($this->xml('etc/crontab.xml')->xpath('//job') as $job) {
            $jobs[] = (string) $job['name'];
        }
        $this->assertCount(1, $jobs, 'the job that makes copies and no other');
    }

    public function testTheModuleLoadsAfterTheModulesItPlugsIntoAndThePackageAsksForWhatItUses(): void
    {
        $sequence = [];
        foreach ($this->xml('etc/module.xml')->module->sequence->module as $module) {
            $sequence[] = (string) $module['name'];
        }
        $composer = json_decode($this->file('composer.json'), true);

        $this->assertSame(['Magento_MediaStorage', 'Magento_Theme'], $sequence);
        $this->assertSame(
            ['php', 'magento/framework', 'magento/module-config', 'magento/module-cron',
                'magento/module-media-storage', 'magento/module-store', 'magento/module-theme'],
            array_keys($composer['require'])
        );
        $this->assertSame(['/rust', '/Test/golden', '/RESEARCH.md'], $composer['archive']['exclude']);
        $this->assertStringContainsString("/Test/golden export-ignore\n", $this->file('.gitattributes'));
        $this->assertSame('magento2-module', $composer['type']);
    }

    public function testThePageLoadsTheRuleAndTheScriptOnlyWhilePageOutputIsOn(): void
    {
        $layout = $this->xml('view/frontend/layout/default.xml');
        $block = $layout->xpath('//block')[0];
        $template = $this->file('view/frontend/templates/picture.phtml');

        $this->assertSame(Settings::XML_PATH_OUTPUT_ENABLED, (string) $block['ifconfig']);
        $this->assertSame('Storeframe_Rustprism::picture.phtml', (string) $block['template']);
        $this->assertStringContainsString('picture[data-rustprism]{display:contents}', $template);
        $this->assertStringContainsString('picture[data-rustprism-probe]{display:none}', $template);
        $this->assertStringContainsString("Storeframe_Rustprism::js/picture-sources.js", $template);
        $this->assertStringContainsString(
            '$secureRenderer->renderTag(',
            $template,
            'so that a content security policy lets them through'
        );
        $this->assertFileExists(dirname(__DIR__, 3) . '/view/frontend/web/js/picture-sources.js');
    }

    public function testTheScriptWatchesAttributeChangesOnceAndNeedsNoLibrary(): void
    {
        $script = $this->file('view/frontend/web/js/picture-sources.js');

        $this->assertSame(1, substr_count($script, 'new window.MutationObserver('));
        $this->assertStringContainsString("attributeFilter: ['src', 'srcset']", $script);
        $this->assertStringContainsString("document.addEventListener('error'", $script);
        $this->assertStringNotContainsString('require(', $script);
        $this->assertStringNotContainsString('define(', $script);
        $this->assertStringNotContainsString('jQuery', $script);
    }

    public function testNoClassUsesTheObjectManagerAndEveryFileIsStrict(): void
    {
        $module = dirname(__DIR__, 3);
        $checked = 0;
        foreach (['Console', 'Cron', 'Model', 'Plugin'] as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($module . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                $code = (string) file_get_contents($file->getPathname());
                $this->assertStringStartsWith("<?php\ndeclare(strict_types=1);\n", $code, $file->getPathname());
                $this->assertStringNotContainsString('ObjectManager::getInstance', $code, $file->getPathname());
                $checked++;
                if ($file->getPathname() === $module . '/Model/Image/Factory.php') {
                    // the framework's image factory, which it extends, takes the object manager
                    continue;
                }
                $this->assertStringNotContainsString('ObjectManagerInterface', $code, $file->getPathname());
            }
        }
        $this->assertGreaterThan(15, $checked);
    }
}
