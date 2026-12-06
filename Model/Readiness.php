<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Filesystem\Driver\Http;
use Magento\Framework\Filesystem\Driver\Zlib;
use Magento\Framework\Filesystem\DriverInterface;

/**
 * What the module needs from the shop it runs in: media files that are plain files on the local file
 * system, and a binary that passes its checks (Model/Binary checks it once per process).
 */
class Readiness
{
    /** Where the shop keeps its media files: 0 for the file system, 1 for the database. */
    private const XML_PATH_MEDIA_STORAGE = 'system/media_storage_configuration/media_storage';

    /**
     * What every driver of a remote storage is. Named as text: the module that declares it need not
     * be installed.
     */
    // phpcs:ignore Magento2.PHP.LiteralNamespaces -- text on purpose: the interface may not exist
    private const REMOTE_DRIVER = 'Magento\\RemoteStorage\\Driver\\RemoteDriverInterface';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Binary $binary
     * @param Filesystem $filesystem
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Binary $binary,
        private readonly Filesystem $filesystem
    ) {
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
        if ((int) $this->scopeConfig->getValue(self::XML_PATH_MEDIA_STORAGE) === 1) {
            return 'media files are kept in the database';
        }
        $driver = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getDriver();
        if (!$this->local($driver)) {
            return 'the media directory is not on the local file system (driver ' . get_class($driver) . ')';
        }
        return null;
    }

    /**
     * Whether a driver reads and writes plain files of the local file system.
     *
     * That is the file driver and whatever is built on it (an interceptor, a preference, a subclass of
     * a module), but not the framework's own subclasses that read from elsewhere (HTTP, compressed
     * streams) and not a driver of a remote storage.
     *
     * @param DriverInterface $driver
     * @return bool
     */
    private function local(DriverInterface $driver): bool
    {
        return $driver instanceof File
            && !$driver instanceof Http
            && !$driver instanceof Zlib
            && !is_a($driver, self::REMOTE_DRIVER);
    }
}
