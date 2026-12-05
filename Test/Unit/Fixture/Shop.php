<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * Stand-ins for the parts of a shop the copies are configured by: settings and the store's base URLs.
 */
class Shop
{
    public const DEFAULTS = [
        Settings::XML_PATH_ENABLED => '1',
        Settings::XML_PATH_FORMATS => 'webp',
        Settings::XML_PATH_QUALITY . 'webp' => '80',
        Settings::XML_PATH_QUALITY . 'avif' => '65',
        Settings::XML_PATH_ROOTS => 'catalog/product,catalog/category,wysiwyg',
        Settings::XML_PATH_ROW_CAP => '0',
        Settings::XML_PATH_THREADS => '0',
        Settings::XML_PATH_OUTPUT_ENABLED => '1',
        Settings::XML_PATH_OUTPUT_QUEUE => '1',
    ];

    /**
     * Settings with the given values over the defaults above.
     *
     * @param array<string, mixed> $values by path
     * @return Settings
     */
    public static function settings(array $values = []): Settings
    {
        $values += self::DEFAULTS;
        $config = new class ($values) implements ScopeConfigInterface {
            /**
             * @param array<string, mixed> $values
             */
            public function __construct(private readonly array $values)
            {
            }

            /**
             * @inheritdoc
             */
            public function getValue($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
            {
                return $this->values[$path] ?? null;
            }

            /**
             * @inheritdoc
             */
            public function isSetFlag($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
            {
                return (bool) ($this->values[$path] ?? false);
            }
        };
        return new Settings($config);
    }

    /**
     * A store manager whose current store has these base URLs.
     *
     * @param string $media the secure base media URL
     * @param string|null $unsecureMedia the plain one; the secure one for null
     * @param string $web the secure base URL
     * @param string|null $unsecureWeb the plain one; the secure one for null
     * @return StoreManagerInterface
     */
    public static function stores(
        string $media = 'https://shop.test/media/',
        ?string $unsecureMedia = null,
        string $web = 'https://shop.test/',
        ?string $unsecureWeb = null
    ): StoreManagerInterface {
        $urls = [
            UrlInterface::URL_TYPE_MEDIA => [true => $media, false => $unsecureMedia ?? $media],
            UrlInterface::URL_TYPE_WEB => [true => $web, false => $unsecureWeb ?? $web],
        ];
        $store = new class ($urls) extends Store {
            /**
             * @param array<string, array<int, string>> $urls
             */
            public function __construct(private readonly array $urls)
            {
            }

            /**
             * @inheritdoc
             */
            public function getBaseUrl($type = UrlInterface::URL_TYPE_LINK, $secure = null)
            {
                return $this->urls[$type][(int) (bool) $secure];
            }

            /**
             * @inheritdoc
             */
            public function getId()
            {
                return 1;
            }
        };
        return new class ($store) implements StoreManagerInterface {
            /**
             * @param StoreInterface $store
             */
            public function __construct(private readonly StoreInterface $store)
            {
            }

            // phpcs:disable Magento2.Annotation.MethodAnnotationStructure, Magento2.CodeAnalysis.EmptyBlock
            public function setIsSingleStoreModeAllowed($value)
            {
            }

            public function hasSingleStore()
            {
                return true;
            }

            public function isSingleStoreMode()
            {
                return true;
            }

            public function getStore($storeId = null)
            {
                return $this->store;
            }

            public function getStores($withDefault = false, $codeKey = false)
            {
                return [$this->store];
            }

            public function getWebsite($websiteId = null)
            {
                throw new \LogicException('not used');
            }

            public function getWebsites($withDefault = false, $codeKey = false)
            {
                return [];
            }

            public function reinitStores()
            {
            }

            public function getDefaultStoreView()
            {
                return $this->store;
            }

            public function getGroup($groupId = null)
            {
                throw new \LogicException('not used');
            }

            public function getGroups($withDefault = false)
            {
                return [];
            }

            public function setCurrentStore($store)
            {
            }
            // phpcs:enable
        };
    }
}
