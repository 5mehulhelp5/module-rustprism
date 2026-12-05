<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Image\Adapter\AdapterInterface;
use Magento\Framework\Image;
use Magento\Framework\Image\Adapter\ConfigInterface;
use Magento\Framework\Interception\ConfigInterface as InterceptionConfig;
use Magento\MediaStorage\Helper\File\Storage\Database;

/**
 * Whether the rustprism program may draw in this process.
 *
 * It may when the setting is on, the binary passes its checks, media files are plain files on the
 * local file system (not in the database, not behind another storage driver), the configured image
 * adapter is GD2, the one whose pictures the program reproduces, and no module has a plugin on the
 * image object. The binary is asked every time, and
 * only when everything else allows it: it notices by itself when its file changed (Model/Binary).
 */
class Readiness
{
    public const XML_PATH_ENABLED = 'rustprism/resize/enabled';
    public const XML_PATH_THREADS = 'rustprism/resize/threads';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Binary $binary
     * @param Filesystem $filesystem
     * @param Database $database
     * @param ConfigInterface $adapterConfig
     * @param InterceptionConfig $interceptionConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Binary $binary,
        private readonly Filesystem $filesystem,
        private readonly Database $database,
        private readonly ConfigInterface $adapterConfig,
        private readonly InterceptionConfig $interceptionConfig
    ) {
    }

    /**
     * The setting.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * Threads for the program; 0 lets it use every core.
     *
     * @return int
     */
    public function threads(): int
    {
        return max(0, (int) $this->scopeConfig->getValue(self::XML_PATH_THREADS));
    }

    /**
     * Null when the binary is usable; otherwise why not.
     *
     * @return string|null
     */
    public function binaryProblem(): ?string
    {
        return $this->binary->problem();
    }

    /**
     * Null when media files are plain local files; otherwise why not.
     *
     * @return string|null
     */
    public function storageProblem(): ?string
    {
        if ($this->database->checkDbUsage()) {
            return 'media files are kept in the database';
        }
        $driver = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getDriver();
        $class = get_class($driver);
        $intercepted = get_parent_class($driver) === File::class && str_ends_with($class, '\\Interceptor');
        if ($class !== File::class && !$intercepted) {
            return 'the media directory is not on the local file system (driver ' . $class . ')';
        }
        return null;
    }

    /**
     * Null when the configured image adapter is the one the program reproduces; otherwise why not.
     *
     * @return string|null
     */
    public function adapterProblem(): ?string
    {
        $alias = (string) $this->adapterConfig->getAdapterAlias();
        if ($alias !== AdapterInterface::ADAPTER_GD2) {
            return sprintf('the configured image adapter is "%s", not %s', $alias, AdapterInterface::ADAPTER_GD2);
        }
        return null;
    }

    /**
     * Null when no module has a plugin on the image object; otherwise that the framework draws.
     *
     * A plugin on `Magento\Framework\Image` expects the picture to be decoded, drawn and saved inside
     * the call it wraps. The recording image only notes those calls and the file is made later, so such
     * a plugin would run before its file exists. Which module, and on which method, plays no part: the
     * framework's interception configuration is asked whether the type has any plugin at all.
     *
     * @return string|null
     */
    public function imageHookProblem(): ?string
    {
        if ($this->interceptionConfig->hasPlugins(Image::class)) {
            return 'another module hooks the image object: core draws';
        }
        return null;
    }

    /**
     * Whether the program may draw.
     *
     * @return bool
     */
    public function ready(): bool
    {
        return $this->enabled()
            && $this->storageProblem() === null
            && $this->adapterProblem() === null
            && $this->imageHookProblem() === null
            && $this->binaryProblem() === null;
    }
}
