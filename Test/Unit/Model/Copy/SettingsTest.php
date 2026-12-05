<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Config\Source\Formats;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * How the settings of the copies are read.
 */
class SettingsTest extends TestCase
{
    /**
     * @param array<string, mixed> $values by path
     * @param array<int, array{string, string}> $asked filled with every path and scope that was read
     * @return Settings
     */
    private function settings(array $values, array &$asked = []): Settings
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $read = static function (string $path, string $scope = 'default') use ($values, &$asked) {
            $asked[] = [$path, $scope];
            return $values[$path] ?? null;
        };
        $config->method('getValue')->willReturnCallback($read);
        $config->method('isSetFlag')->willReturnCallback(
            static fn (string $path, string $scope = 'default'): bool => (bool) $read($path, $scope)
        );
        return new Settings($config);
    }

    public function testNothingIsOnWithoutValues(): void
    {
        $settings = $this->settings([]);

        $this->assertFalse($settings->enabled());
        $this->assertFalse($settings->outputEnabled());
        $this->assertFalse($settings->queueFromPages());
        $this->assertSame([], $settings->formats());
        $this->assertSame([], $settings->roots());
        $this->assertSame(0, $settings->rowCap());
        $this->assertSame(0, $settings->threads());
    }

    public function testFormatsComeInTheOrderAPageOffersThemAndUnknownOnesAreDropped(): void
    {
        $this->assertSame(['webp'], $this->settings([Settings::XML_PATH_FORMATS => 'webp'])->formats());
        $this->assertSame(
            ['avif', 'webp'],
            $this->settings([Settings::XML_PATH_FORMATS => 'WebP, jxl,avif'])->formats()
        );
    }

    public function testAQualityOutsideOneToHundredIsTheMeasuredDefault(): void
    {
        $settings = $this->settings([
            Settings::XML_PATH_QUALITY . 'webp' => '72',
            Settings::XML_PATH_QUALITY . 'avif' => '0',
        ]);

        $this->assertSame(72, $settings->quality('webp'));
        $this->assertSame(65, $settings->quality('avif'));
        $this->assertSame(80, $this->settings([Settings::XML_PATH_QUALITY . 'webp' => 'high'])->quality('webp'));
        $this->assertSame(80, $this->settings([Settings::XML_PATH_QUALITY . 'webp' => '101'])->quality('webp'));
    }

    public function testRootsAreSplitOnCommasAndLinesAndLoseTheirSlashes(): void
    {
        $settings = $this->settings([Settings::XML_PATH_ROOTS => "catalog/product,/catalog/category/\n wysiwyg\ncatalog/product"]);

        $this->assertSame(['catalog/product', 'catalog/category', 'wysiwyg'], $settings->roots());
    }

    public function testNumbersAreNeverNegative(): void
    {
        $settings = $this->settings([Settings::XML_PATH_ROW_CAP => '-5', Settings::XML_PATH_THREADS => '-1']);

        $this->assertSame(0, $settings->rowCap());
        $this->assertSame(0, $settings->threads());
        $this->assertSame(3, $this->settings([Settings::XML_PATH_THREADS => '3'])->threads());
    }

    public function testMakingCopiesIsReadShopWideAndPageOutputForTheStore(): void
    {
        $asked = [];
        $settings = $this->settings([
            Settings::XML_PATH_ENABLED => '1',
            Settings::XML_PATH_OUTPUT_ENABLED => '1',
            Settings::XML_PATH_OUTPUT_QUEUE => '1',
        ], $asked);

        $this->assertTrue($settings->enabled());
        $this->assertTrue($settings->outputEnabled());
        $this->assertTrue($settings->queueFromPages());
        $this->assertSame([
            [Settings::XML_PATH_ENABLED, 'default'],
            [Settings::XML_PATH_OUTPUT_ENABLED, ScopeInterface::SCOPE_STORE],
            [Settings::XML_PATH_OUTPUT_QUEUE, ScopeInterface::SCOPE_STORE],
        ], $asked);
    }

    public function testTheSettingOffersEveryFormatTheProgramWrites(): void
    {
        $values = array_column((new Formats())->toOptionArray(), 'value');

        $this->assertSame(Settings::FORMATS, $values);
        $this->assertSame(Settings::FORMATS, array_keys(Settings::MIME));
        $this->assertSame(Settings::FORMATS, array_keys(Settings::QUALITY));
    }
}
