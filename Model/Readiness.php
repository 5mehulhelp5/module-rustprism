<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Driver\File;

/**
 * What the module needs from the shop it runs in: media files that are plain files on the local file
 * system, and a binary that passes its checks. The binary is asked every time: it notices by itself
 * when its file changed (Model/Binary).
 */
class Readiness
{
    /** Where the shop keeps its media files: 0 for the file system, 1 for the database. */
    private const XML_PATH_MEDIA_STORAGE = 'system/media_storage_configuration/media_storage';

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
        $class = get_class($driver);
        $intercepted = get_parent_class($driver) === File::class && str_ends_with($class, '\\Interceptor');
        if ($class !== File::class && !$intercepted) {
            return 'the media directory is not on the local file system (driver ' . $class . ')';
        }
        return null;
    }
}
