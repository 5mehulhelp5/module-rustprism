<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Etc;

use Magento\Framework\View\Element\Template;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Console\Command\Convert;
use Storeframe\Rustprism\Model\Config\Source\Formats;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\WorkList;

/**
 * The configuration and storefront files of the copies: defaults, admin fields, wiring, and what a
 * page loads while page output is on.
 */
class CopyConfigFilesTest extends TestCase
{
    private function file(string $file): string
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $this->assertNotFalse($content, $file);
        return $content;
    }

    private function xml(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_string($this->file($file));
        $this->assertNotFalse($xml, $file);
        return $xml;
    }

    public function testEverythingIsOffByDefaultWithTheMeasuredValues(): void
    {
        $defaults = $this->xml('etc/config.xml')->default->rustprism;

        $this->assertSame('0', (string) $defaults->compression->enabled);
        $this->assertSame('webp', (string) $defaults->compression->formats);
        $this->assertSame('80', (string) $defaults->compression->quality_webp);
        $this->assertSame('65', (string) $defaults->compression->quality_avif);
        $this->assertSame('catalog/product,catalog/category,wysiwyg', (string) $defaults->compression->roots);
        $this->assertGreaterThan(0, (int) (string) $defaults->compression->row_cap);
        $this->assertSame('0', (string) $defaults->compression->threads);
        $this->assertSame('0', (string) $defaults->output->enabled);
        $this->assertSame('0', (string) $defaults->output->queue);
        $this->assertSame(Settings::QUALITY, ['avif' => (int) (string) $defaults->compression->quality_avif,
            'webp' => (int) (string) $defaults->compression->quality_webp]);
    }

    public function testEverySettingTheCodeReadsHasADefaultAndAnAdminField(): void
    {
        $paths = array_map('strval', $this->xml('etc/adminhtml/system.xml')->xpath('//field/config_path'));
        $defaults = $this->xml('etc/config.xml');
        $read = [Settings::XML_PATH_ENABLED, Settings::XML_PATH_FORMATS, Settings::XML_PATH_QUALITY . 'webp',
            Settings::XML_PATH_QUALITY . 'avif', Settings::XML_PATH_ROOTS, Settings::XML_PATH_ROW_CAP,
            Settings::XML_PATH_THREADS, Settings::XML_PATH_OUTPUT_ENABLED, Settings::XML_PATH_OUTPUT_QUEUE];

        foreach ($read as $path) {
            $this->assertContains($path, $paths);
            $this->assertCount(1, $defaults->xpath('/config/default/' . $path), $path);
        }
        $this->assertSame(array_merge(['rustprism/resize/enabled', 'rustprism/resize/threads'], $read), $paths);
    }

    public function testMakingCopiesIsSetShopWideAndPageOutputPerWebsiteOrStore(): void
    {
        $system = $this->xml('etc/adminhtml/system.xml');
        foreach ($system->xpath('//group/field') as $field) {
            $perStore = str_starts_with((string) $field->config_path, 'rustprism/output/');
            $this->assertSame(
                ['1', $perStore ? '1' : '0', $perStore ? '1' : '0'],
                [(string) $field['showInDefault'], (string) $field['showInWebsite'], (string) $field['showInStore']],
                (string) $field->config_path
            );
        }
        $formats = $system->xpath('//field[config_path="rustprism/compression/formats"]')[0];
        $this->assertSame('multiselect', (string) $formats['type']);
        $this->assertSame(Formats::class, (string) $formats->source_model);
    }

    public function testTheServiceContractAndTheCommandAreWired(): void
    {
        $di = $this->xml('etc/di.xml');
        $preferences = $di->xpath('/config/preference');

        $this->assertCount(1, $preferences);
        $this->assertSame([WorkListInterface::class, WorkList::class], [(string) $preferences[0]['for'], (string) $preferences[0]['type']]);
        $this->assertContains(Convert::class, array_map('strval', $di->xpath('//argument[@name="commands"]/item')));
    }

    public function testThePackageAsksForTheModulesItUses(): void
    {
        $composer = json_decode($this->file('composer.json'), true);

        foreach (['magento/module-cron', 'magento/module-theme', 'magento/module-store', 'magento/module-catalog'] as $package) {
            $this->assertArrayHasKey($package, $composer['require']);
        }
    }

    public function testThePageLoadsTheRuleAndTheScriptOnlyWhilePageOutputIsOn(): void
    {
        $layout = $this->xml('view/frontend/layout/default.xml');
        $blocks = $layout->xpath('//block');

        $this->assertCount(1, $blocks);
        $this->assertSame(Settings::XML_PATH_OUTPUT_ENABLED, (string) $blocks[0]['ifconfig']);
        $this->assertSame(Template::class, (string) $blocks[0]['class']);
        $this->assertSame('Storeframe_Rustprism::picture.phtml', (string) $blocks[0]['template']);
        $this->assertSame([], $layout->xpath('//head/*'), 'nothing is loaded unconditionally');

        $template = $this->file('view/frontend/templates/picture.phtml');
        $this->assertStringContainsString("renderTag('style', [], 'picture[data-rustprism]{display:contents}', false)", $template);
        $this->assertStringContainsString("getViewFileUrl('Storeframe_Rustprism::js/picture-sources.js')", $template);
        $this->assertSame(2, substr_count($template, '$secureRenderer->renderTag('), 'both tags go through the secure renderer');
        $this->assertStringNotContainsString('<script', $template);
        $this->assertStringNotContainsString('<style', $template);
    }

    public function testTheScriptWatchesAttributeChangesOnceAndNeedsNoLibrary(): void
    {
        $script = $this->file('view/frontend/web/js/picture-sources.js');
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $script);

        $this->assertSame(1, substr_count($code, 'MutationObserver(function'));
        $this->assertStringContainsString("attributeFilter: ['src', 'srcset']", $code);
        $this->assertStringContainsString('attributes: true', $code);
        $this->assertStringNotContainsString('childList', $code);
        $this->assertStringContainsString("'data-rustprism'", $code);
        foreach (['jQuery', '$(', 'require(', 'define(', 'eval(', 'innerHTML', 'document.write', 'setInterval'] as $unwanted) {
            $this->assertStringNotContainsString($unwanted, $code, $unwanted);
        }
        $this->assertStringNotContainsString('class', strtolower($code), 'no class name of any theme or module is looked at');
    }
}
