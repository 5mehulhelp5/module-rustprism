<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Config\Source\Formats;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * The three settings and the values that are fixed.
 */
class SettingsTest extends TestCase
{
    public function testTheFormatsComeInTheOrderAPageOffersThem(): void
    {
        foreach ([
            'webp' => ['webp'],
            'avif' => ['avif'],
            'avif,webp' => ['avif', 'webp'],
            'webp,avif' => ['avif', 'webp'],
            ' WebP , AVIF ' => ['avif', 'webp'],
            'webp,jxl,webp' => ['webp'],
            '' => [],
            'jpeg' => [],
        ] as $value => $formats) {
            $this->assertSame(
                $formats,
                Shop::settings([Settings::XML_PATH_FORMATS => $value])->formats(),
                (string) $value
            );
        }
    }

    public function testEveryChoiceOfTheAdminFieldIsUnderstood(): void
    {
        $values = array_column((new Formats())->toOptionArray(), 'value');

        $this->assertSame(['webp', 'avif', 'avif,webp'], $values);
        foreach ($values as $value) {
            $this->assertNotSame([], Shop::settings([Settings::XML_PATH_FORMATS => $value])->formats(), $value);
        }
    }

    public function testTheSwitchesAreReadAsFlags(): void
    {
        $on = Shop::settings();
        $off = Shop::settings([Settings::XML_PATH_ENABLED => '0', Settings::XML_PATH_OUTPUT_ENABLED => '0']);

        $this->assertTrue($on->enabled());
        $this->assertTrue($on->outputEnabled());
        $this->assertFalse($off->enabled());
        $this->assertFalse($off->outputEnabled());
    }

    public function testPageOutputIsReadForTheStoreAndMakingCopiesForTheShop(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects($this->exactly(2))->method('isSetFlag')->willReturnCallback(
            function (string $path, string $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT): bool {
                $perStore = $path === Settings::XML_PATH_OUTPUT_ENABLED;
                $this->assertSame(
                    $perStore ? ScopeInterface::SCOPE_STORE : ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                    $scope,
                    $path
                );
                return true;
            }
        );
        $settings = new Settings($config);

        $settings->enabled();
        $settings->outputEnabled();
    }

    public function testEveryFormatHasItsQualityAndItsMediaType(): void
    {
        $this->assertSame(['avif' => 65, 'webp' => 80], Settings::QUALITY);
        $this->assertSame(Settings::FORMATS, array_keys(Settings::QUALITY));
        $this->assertSame(Settings::FORMATS, array_keys(Settings::MIME));
        $this->assertLessThan(
            300.0,
            Settings::BUDGET,
            'a run ends before the next one of the five-minute schedule starts'
        );
    }
}
