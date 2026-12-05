<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Image\Adapter\AdapterInterface;
use Magento\Framework\Image\Adapter\ConfigInterface;
use Magento\MediaStorage\Helper\File\Storage\Database;

/**
 * Whether the rustprism program may draw in this process.
 *
 * It may when the setting is on, the binary passes its checks, media files are plain files on the
 * local file system (not in the database, not behind another storage driver) and the configured image
 * adapter is GD2, the one whose pictures the program reproduces. The binary is checked once per
 * process, and only when everything cheaper allows it.
 */
class Readiness
{
    public const XML_PATH_ENABLED = 'rustprism/resize/enabled';
    public const XML_PATH_THREADS = 'rustprism/resize/threads';

    /**
     * @var bool
     */
    private bool $binaryChecked = false;

    /**
     * @var string|null
     */
    private ?string $binaryProblem = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Binary $binary
     * @param Filesystem $filesystem
     * @param Database $database
     * @param ConfigInterface $adapterConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Binary $binary,
        private readonly Filesystem $filesystem,
        private readonly Database $database,
        private readonly ConfigInterface $adapterConfig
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
     * Null when the binary is usable; otherwise why not. Checked once per process.
     *
     * @return string|null
     */
    public function binaryProblem(): ?string
    {
        if (!$this->binaryChecked) {
            $this->binaryProblem = $this->binary->problem();
            $this->binaryChecked = true;
        }
        return $this->binaryProblem;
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
     * Whether the program may draw.
     *
     * @return bool
     */
    public function ready(): bool
    {
        return $this->enabled()
            && $this->storageProblem() === null
            && $this->adapterProblem() === null
            && $this->binaryProblem() === null;
    }
}
