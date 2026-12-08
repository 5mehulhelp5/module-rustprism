<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Image\Adapter\ConfigInterface as AdapterConfig;
use Magento\Framework\Interception\ConfigInterface as InterceptionConfig;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Image\Gate;
use Storeframe\Rustprism\Model\Readiness;

/**
 * Stand-ins for the parts of a shop the module is configured by: settings, the store's base URLs, the
 * configured image adapter and the plugins of other modules.
 */
class Shop
{
    public const DEFAULTS = [
        Settings::XML_PATH_ENABLED => '1',
        Settings::XML_PATH_FORMATS => 'webp',
        Settings::XML_PATH_OUTPUT_ENABLED => '1',
    ];

    /**
     * Settings with the given values over the defaults above.
     *
     * @param array<string, mixed> $values by path
     * @return Settings
     */
    public static function settings(array $values = []): Settings
    {
        return new Settings(self::config($values));
    }

    /**
     * A configuration with the given values over the defaults above.
     *
     * @param array<string, mixed> $values by path
     * @return ScopeConfigInterface
     */
    public static function config(array $values = []): ScopeConfigInterface
    {
        $values += self::DEFAULTS;
        return new class ($values) implements ScopeConfigInterface {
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
    }

    /**
     * The image adapter configuration of a shop set to that adapter.
     *
     * @param string $adapterAlias
     * @return AdapterConfig
     */
    public static function adapterConfig(string $adapterAlias = 'GD2'): AdapterConfig
    {
        return new class ($adapterAlias) implements AdapterConfig {
            /**
             * @param string $alias
             */
            public function __construct(private readonly string $alias)
            {
            }

            /**
             * @inheritdoc
             */
            public function getAdapterAlias()
            {
                return $this->alias;
            }

            /**
             * @inheritdoc
             */
            public function getAdapters()
            {
                return [];
            }
        };
    }

    /**
     * The gate of the resize part in a shop with those plugins.
     *
     * @param Readiness $readiness
     * @param array<string, mixed> $values settings by path, over the defaults above
     * @param string[] $hooked the types the interception configuration knows plugins for
     * @return Gate
     */
    public static function gate(Readiness $readiness, array $values = [], array $hooked = []): Gate
    {
        $interception = new class ($hooked) implements InterceptionConfig {
            /**
             * @param string[] $hooked
             */
            public function __construct(private readonly array $hooked)
            {
            }

            /**
             * @inheritdoc
             */
            public function hasPlugins($type)
            {
                return in_array($type, $this->hooked, true);
            }

            /**
             * @inheritdoc
             */
            public function initialize($classDefinitions = []) // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
            {
            }
        };
        return new Gate(self::config($values), $readiness, $interception);
    }

    /**
     * A store manager whose current store has these base URLs.
     *
     * It is as long as the store manager interface has methods to write out.
     *
     * @param string $media the secure base media URL
     * @param string|null $unsecureMedia the plain one; the secure one for null
     * @param string $web the secure base URL
     * @param string|null $unsecureWeb the plain one; the secure one for null
     * @return StoreManagerInterface
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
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
