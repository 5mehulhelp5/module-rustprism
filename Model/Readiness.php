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
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * What the module needs from the shop it runs in: media files that are plain files on the local file
 * system, and a binary that passes its checks (Model/Binary checks it once per process).
 */
class Readiness
{
    /** Where the shop keeps its media files: 0 for the file system, 1 for the database. */
    private const XML_PATH_MEDIA_STORAGE = 'system/media_storage_configuration/media_storage';

    /**
     * A file in the copy folder that says the folder is this module's. Its content names the rule
     * its markers were left under; empty for a folder from before 0.4.13.
     */
    public const OWNER_FILE = '.rustprism';

    /** An empty file in the copy folder: the pass that makes the quick format alone came through. */
    private const FIRST_PASS_FILE = '.first-pass';

    /** The rule markers are left under today: a copy is kept unless it is larger than its original. */
    private const MARKER_RULE = '2';

    /** The name the copy folder had before; such a folder is renamed once. */
    private const FORMER_FOLDER = 'rustprism';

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
     * Null when the copy folder is absent, empty or this module's; otherwise why it is not used.
     *
     * The folder has a plain name, so something else may have made one of that name. A run removes
     * copies whose original is gone, which must never happen to files of somebody else.
     *
     * @return string|null
     */
    public function folderProblem(): ?string
    {
        $folder = Settings::COPY_FOLDER;
        try {
            $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
            if (!$media->isExist($folder) || $media->isExist($folder . '/' . self::OWNER_FILE)
                || $media->read($folder) === []) {
                return null;
            }
        } catch (\Throwable $e) {
            return 'the folder of the copies cannot be read: ' . $e->getMessage();
        }
        return 'the folder ' . $folder . ' in the media directory holds files that are not this module\'s';
    }

    /**
     * Marks the copy folder as this module's; a folder under the former name is taken over first.
     *
     * @return void
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function prepareFolder(): void
    {
        $folder = Settings::COPY_FOLDER;
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        if ($media->isExist($folder . '/' . self::OWNER_FILE)) {
            return;
        }
        if (!$media->isExist($folder) && $media->isDirectory(self::FORMER_FOLDER)) {
            $media->getDriver()->rename(
                $media->getAbsolutePath(self::FORMER_FOLDER),
                $media->getAbsolutePath($folder)
            );
        }
        $media->writeFile($folder . '/' . self::OWNER_FILE, '');
    }

    /**
     * Whether the markers of the copy folder were left under today's rule.
     *
     * True also when that cannot be read: nothing is done on a guess.
     *
     * @return bool
     */
    public function markersCurrent(): bool
    {
        try {
            $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
            return trim($media->readFile(Settings::COPY_FOLDER . '/' . self::OWNER_FILE)) === self::MARKER_RULE;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Writes down that the markers of the copy folder are of today's rule.
     *
     * @return void
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function noteMarkerRule(): void
    {
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)
            ->writeFile(Settings::COPY_FOLDER . '/' . self::OWNER_FILE, self::MARKER_RULE);
    }

    /**
     * Whether the pass that makes the quick format alone has come through the whole media directory.
     *
     * True also when that cannot be read: the usual walk makes every format then.
     *
     * @return bool
     */
    public function firstPassDone(): bool
    {
        try {
            return $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)
                ->isExist(Settings::COPY_FOLDER . '/' . self::FIRST_PASS_FILE);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Writes down that the pass with the quick format alone came through.
     *
     * @return void
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function noteFirstPass(): void
    {
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)
            ->writeFile(Settings::COPY_FOLDER . '/' . self::FIRST_PASS_FILE, '');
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
