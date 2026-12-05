<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Storeframe\Rustprism\Model\WorkList;

/**
 * Finds pictures in the media directory and adds them to the work list, for `rustprism:convert`.
 *
 * Folders are read one at a time and the pictures found are added in lists of five hundred, so the
 * memory in use does not grow with the number of pictures. Only names are read here; the work list
 * looks at the files later. The copy folder, temporary folders and the folders of captchas, imports,
 * customers and downloadable products are never entered, and neither is a folder below the start that
 * is a link: its pictures are found where they really are, and a link that leads back up never ends.
 */
class Discovery
{
    private const CHUNK = 500;

    /** Folders below this depth are not entered. */
    private const MAX_DEPTH = 32;

    /**
     * @param Filesystem $filesystem
     * @param Locator $locator
     * @param Settings $settings
     * @param WorkList $workList
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly Locator $locator,
        private readonly Settings $settings,
        private readonly WorkList $workList
    ) {
    }

    /**
     * Adds the pictures of the configured folders, or of one folder or file under the media directory.
     *
     * @param string|null $path a media-relative folder or file; null for the configured folders
     * @param list<string>|null $formats null for the configured formats
     * @return array{found:int, added:int, full:bool} `full`: the search ended because the work list is full
     */
    public function add(?string $path = null, ?array $formats = null): array
    {
        // the directory for writing is the one that also hands out its driver; nothing is written here
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $result = ['found' => 0, 'added' => 0, 'full' => false];
        $list = [];
        foreach ($this->pictures($media, $path) as $picture) {
            $result['found']++;
            $list[] = $picture;
            if (count($list) >= self::CHUNK && !$this->flush($list, $formats, $result)) {
                return $result;
            }
        }
        $this->flush($list, $formats, $result);
        return $result;
    }

    /**
     * Adds a list of pictures; false when the work list is full afterwards.
     *
     * @param list<string> $list emptied here
     * @param list<string>|null $formats
     * @param array{found:int,added:int,full:bool} $result
     * @return bool
     */
    private function flush(array &$list, ?array $formats, array &$result): bool
    {
        if ($list !== []) {
            $result['added'] += $this->workList->add($list, $formats);
            $list = [];
            $result['full'] = $this->workList->full();
        }
        return !$result['full'];
    }

    /**
     * The pictures to add, one at a time.
     *
     * @param WriteInterface $media
     * @param string|null $path
     * @return \Generator<string>
     */
    private function pictures(WriteInterface $media, ?string $path): \Generator
    {
        $starts = $path === null ? $this->settings->roots() : [trim($path, '/')];
        foreach ($starts as $start) {
            try {
                if ($start === '' || $this->locator->excluded($start)) {
                    continue;
                }
                if ($media->isFile($start)) {
                    if ($this->locator->eligible($start, false)) {
                        yield $start;
                    }
                    continue;
                }
                if (!$media->isDirectory($start)) {
                    continue;
                }
            } catch (\Throwable $e) {
                // a path the media directory does not accept names no picture
                continue;
            }
            yield from $this->walk($media, $start);
        }
    }

    /**
     * The pictures in a folder and the folders below it.
     *
     * @param WriteInterface $media
     * @param string $start
     * @return \Generator<string>
     */
    private function walk(WriteInterface $media, string $start): \Generator
    {
        $driver = $media->getDriver();
        $root = rtrim((string) $driver->getRealPath($media->getAbsolutePath()), '/');
        $folders = [[$start, 0]];
        while ($folders !== []) {
            [$folder, $depth] = array_pop($folders);
            try {
                $entries = $media->read($folder);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($entries as $entry) {
                $entry = (string) $entry;
                if ($this->locator->excluded($entry)) {
                    continue;
                }
                if ($this->locator->eligible($entry, false)) {
                    if ($media->isFile($entry)) {
                        yield $entry;
                    }
                } elseif ($depth < self::MAX_DEPTH && $media->isDirectory($entry)
                    && $driver->getRealPath($media->getAbsolutePath($entry)) === $root . '/' . $entry) {
                    $folders[] = [$entry, $depth + 1];
                }
            }
        }
    }
}
