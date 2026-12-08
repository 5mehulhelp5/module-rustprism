<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Storeframe\Rustprism\Model\Clock;

/**
 * Walks the media directory: the pictures that get copies, and the copy folder for what is left of
 * originals that are gone.
 *
 * Folders are read one at a time, in the order of their names, so the memory in use does not grow
 * with the number of pictures and a walk can go on after any picture it stopped at. Each entry is
 * looked at once (one `stat`, through the directory's driver). A folder below the media directory
 * that holds a `.htaccess` file is somebody's private folder and is not entered either: its pictures
 * must not get copies that the web server hands out. The copy folder, Magento's temporary and import
 * folders and the folders the web server does not hand out are never entered (Model/Copy/Locator),
 * and neither is a folder that is a link: its pictures are found where they really are, and a link
 * that leads back up never ends.
 */
class Walker
{
    /** Folders below this depth are not entered. */
    private const MAX_DEPTH = 32;

    /** Seconds after which a temporary file of the program in the copy folder is a leftover. */
    private const LEFTOVER_AFTER = 3600;

    private const TYPE_MASK = 0170000;
    private const TYPE_FOLDER = 0040000;
    private const TYPE_FILE = 0100000;

    /** A folder with a file of this name keeps its own rules for the web server. */
    private const PRIVATE_MARK = '.htaccess';

    /**
     * @param Filesystem $filesystem
     * @param Locator $locator
     * @param Clock $clock
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly Locator $locator,
        private readonly Clock $clock
    ) {
    }

    /**
     * The pictures that get copies, in the order of the walk.
     *
     * Media-relative path => size and modification time.
     *
     * @param string|null $start a media-relative folder or file; null for the whole media directory
     * @param string|null $after a walk of the whole directory goes on behind this path (the last one of
     *     an earlier walk)
     * @return \Generator<string, array{size:int, mtime:int}>
     */
    public function pictures(?string $start = null, ?string $after = null): \Generator
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $start = $start === null ? '' : trim($start, '/');
        $root = $this->root($media);
        if ($start !== '') {
            if (!$this->walkable($start)) {
                return;
            }
            $file = $this->locator->eligible($start) ? $this->locator->stat($start) : null;
            if ($file !== null) {
                yield $start => $file;
                return;
            }
            if ($media->getDriver()->getRealPath($root . '/' . $start) !== $root . '/' . $start) {
                return;
            }
            $after = null;
        }
        $trail = $after === null || $after === '' ? null : explode('/', $after);
        yield from $this->walk($media, $root, $start, $trail, 0);
    }

    /**
     * Whether a walk may start at a path.
     *
     * It may at a plain one, outside the folders that get no copies and outside every private folder.
     *
     * @param string $start a media-relative folder or file
     * @return bool
     */
    private function walkable(string $start): bool
    {
        if (!$this->locator->plain($start) || $this->locator->excluded($start)) {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- a media-relative path, taken apart as text
        for ($up = dirname($start); $up !== '.'; $up = dirname($up)) {
            if ($this->locator->stat($up . '/' . self::PRIVATE_MARK) !== null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Where an entry of a folder lies to the path the walk goes on behind.
     *
     * @param string $name
     * @param list<string>|null $trail the segments of that path from this folder on; set to null by
     *     the first entry that comes after it, as do all the following ones
     * @return array{0:bool, 1:list<string>|null} whether the entry is walked, and the trail for what
     *     is below it
     */
    private function place(string $name, ?array &$trail): array
    {
        if ($trail === null) {
            return [true, null];
        }
        $order = strcmp($name, $trail[0]);
        if ($order < 0 || ($order === 0 && count($trail) === 1)) {
            return [false, null];
        }
        if ($order === 0) {
            return [true, array_slice($trail, 1)];
        }
        $trail = null;
        return [true, null];
    }

    /**
     * The pictures of a folder and of the folders below it.
     *
     * One loop over the entries of the folder, with its checks in the order that spares looks at the
     * file system. It stays in one piece because that order is the point of it.
     *
     * @param WriteInterface $media
     * @param string $root the real path of the media directory
     * @param string $folder media-relative; '' for the media directory itself
     * @param list<string>|null $trail the segments of the path the walk goes on behind, from this folder
     *     on; null when everything here comes after it
     * @param int $depth
     * @return \Generator<string, array{size:int, mtime:int}>
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private function walk(WriteInterface $media, string $root, string $folder, ?array $trail, int $depth): \Generator
    {
        $driver = $media->getDriver();
        $prefix = $folder === '' ? '' : $folder . '/';
        $names = $this->entries($media, $folder);
        if ($folder !== '' && in_array(self::PRIVATE_MARK, $names, true)) {
            return;
        }
        foreach ($names as $name) {
            [$walked, $behind] = $this->place($name, $trail);
            if (!$walked) {
                continue;
            }
            $path = $prefix . $name;
            if ($this->locator->skipped($name, $folder === '') || strlen($path) > Locator::MAX_PATH) {
                continue;
            }
            try {
                $stat = $driver->stat($root . '/' . $path);
            } catch (\Throwable $e) {
                continue;
            }
            $type = (int) $stat['mode'] & self::TYPE_MASK;
            if ($type === self::TYPE_FILE) {
                if ($this->locator->picture($name)) {
                    yield $path => ['size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
                }
            } elseif ($type === self::TYPE_FOLDER && $depth < self::MAX_DEPTH
                && $driver->getRealPath($root . '/' . $path) === $root . '/' . $path) {
                yield from $this->walk($media, $root, $path, $behind, $depth + 1);
            }
        }
    }

    /**
     * Removes from the copy folder what belongs to no original any more.
     *
     * Copies and markers whose original is gone, the folders that are empty afterwards, and temporary
     * files the program left more than an hour ago. Other files are left alone.
     *
     * @return int the files removed
     */
    public function clean(): int
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        try {
            if (!$media->isDirectory(Settings::COPY_FOLDER)) {
                return 0;
            }
        } catch (\Throwable $e) {
            return 0;
        }
        $removed = 0;
        $this->cleanFolder($media, $this->root($media), Settings::COPY_FOLDER, 0, $removed);
        return $removed;
    }

    /**
     * Removes every marker from the copy folder, so that those originals are tried again.
     *
     * @return int the markers removed
     */
    public function forget(): int
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        try {
            if (!$media->isDirectory(Settings::COPY_FOLDER)) {
                return 0;
            }
        } catch (\Throwable $e) {
            return 0;
        }
        $removed = 0;
        $this->forgetFolder($media, $this->root($media), Settings::COPY_FOLDER, 0, $removed);
        return $removed;
    }

    /**
     * Removes the markers of one folder of the copy folder and of the folders in it.
     *
     * @param WriteInterface $media
     * @param string $root
     * @param string $folder media-relative, inside the copy folder
     * @param int $depth
     * @param int $removed counted up
     * @return void
     */
    private function forgetFolder(WriteInterface $media, string $root, string $folder, int $depth, int &$removed): void
    {
        $driver = $media->getDriver();
        foreach ($this->entries($media, $folder) as $name) {
            $path = $root . '/' . $folder . '/' . $name;
            try {
                $stat = $driver->stat($path);
                $type = (int) $stat['mode'] & self::TYPE_MASK;
                if ($type === self::TYPE_FOLDER) {
                    if ($depth < self::MAX_DEPTH && $driver->getRealPath($path) === $path) {
                        $this->forgetFolder($media, $root, $folder . '/' . $name, $depth + 1, $removed);
                    }
                } elseif ($type === self::TYPE_FILE && (int) $stat['size'] === 0
                    && in_array(substr($name, (int) strrpos($name, '.') + 1), Settings::FORMATS, true)) {
                    $driver->deleteFile($path);
                    $removed++;
                }
            } catch (\Throwable $e) {
                // what cannot be looked at or removed stays where it is
                continue;
            }
        }
    }

    /**
     * Cleans one folder of the copy folder; true when nothing is left in it.
     *
     * The folder of the originals is read once and every copy is looked up in its names, so a copy
     * that has its original costs no look at the file system of its own. It stays in one piece: one
     * loop in which every entry is kept, removed or entered, under one catch for whatever fails.
     *
     * @param WriteInterface $media
     * @param string $root
     * @param string $folder media-relative, inside the copy folder
     * @param int $depth
     * @param int $removed counted up
     * @return bool
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private function cleanFolder(WriteInterface $media, string $root, string $folder, int $depth, int &$removed): bool
    {
        $driver = $media->getDriver();
        $originals = $this->originals($media, $root, (string) substr($folder, strlen(Settings::COPY_FOLDER) + 1));
        $left = 0;
        foreach ($this->entries($media, $folder) as $name) {
            $path = $folder . '/' . $name;
            $dot = strrpos($name, '.');
            $copy = $dot !== false && in_array(substr($name, $dot + 1), Settings::FORMATS, true);
            if ($copy && ($originals === null || isset($originals[substr($name, 0, $dot)]))) {
                $left++;
                continue;
            }
            try {
                $stat = $driver->stat($root . '/' . $path);
                $type = (int) $stat['mode'] & self::TYPE_MASK;
                if ($type === self::TYPE_FOLDER && $depth < self::MAX_DEPTH
                    && $driver->getRealPath($root . '/' . $path) === $root . '/' . $path) {
                    if ($this->cleanFolder($media, $root, $path, $depth + 1, $removed)) {
                        $driver->deleteDirectory($root . '/' . $path);
                        continue;
                    }
                } elseif ($type === self::TYPE_FILE && ($copy || $this->leftover($name, (int) $stat['mtime']))) {
                    $driver->deleteFile($root . '/' . $path);
                    $removed++;
                    continue;
                }
            } catch (\Throwable $e) {
                // what cannot be looked at or removed stays where it is
                $left++;
                continue;
            }
            $left++;
        }
        return $left === 0;
    }

    /**
     * The names in a folder of originals, as keys.
     *
     * None when the folder is gone, and null when it is there and cannot be read (nothing is known
     * about its pictures then).
     *
     * @param WriteInterface $media
     * @param string $root
     * @param string $folder media-relative; '' for the media directory itself
     * @return array<string, int>|null
     */
    private function originals(WriteInterface $media, string $root, string $folder): ?array
    {
        $driver = $media->getDriver();
        $absolute = $folder === '' ? $root : $root . '/' . $folder;
        try {
            $names = [];
            foreach ($driver->readDirectory($absolute) as $path) {
                $names[substr((string) $path, (int) strrpos((string) $path, '/') + 1)] = 1;
            }
            return $names;
        } catch (\Throwable $e) {
            try {
                return $driver->isExists($absolute) ? null : [];
            } catch (\Throwable $e) {
                return null;
            }
        }
    }

    /**
     * Whether a file of the copy folder is a temporary file the program left more than an hour ago.
     *
     * @param string $name
     * @param int $mtime
     * @return bool
     */
    private function leftover(string $name, int $mtime): bool
    {
        return preg_match('/^\..+\.\d+-\d+\.tmp$/', $name) === 1
            && $mtime < (int) $this->clock->now() - self::LEFTOVER_AFTER;
    }

    /**
     * The pictures and their copies in numbers, from one walk.
     *
     * Per format: `copies` with the bytes of their originals and their own, `markers` (tried, no
     * copy) and `waiting` (nothing yet, or older than the original).
     *
     * @param list<string> $formats
     * @return array{pictures:int, bytes:int, formats:array<string, array{copies:int, bytes_in:int, bytes_out:int,
     *     markers:int, waiting:int}>}
     */
    public function count(array $formats): array
    {
        $totals = ['pictures' => 0, 'bytes' => 0, 'formats' => []];
        foreach ($formats as $format) {
            $totals['formats'][$format] = ['copies' => 0, 'bytes_in' => 0, 'bytes_out' => 0, 'markers' => 0,
                'waiting' => 0];
        }
        $standIn = in_array(Settings::FORMATS[0], $formats, true);
        foreach ($this->pictures() as $path => $picture) {
            $totals['pictures']++;
            $totals['bytes'] += $picture['size'];
            $kinds = [];
            foreach ($formats as $format) {
                $state = $this->locator->copyState($path, $format, $picture['mtime']);
                $kinds[$format] = $state['kind'] ?? null;
                if ($state === null && $format === Settings::FIRST_FORMAT && $standIn
                    && ($kinds[Settings::FORMATS[0]] ?? null) === 'copy') {
                    // no stand-in is made for a picture that has its best copy
                    continue;
                }
                if ($state === null) {
                    $totals['formats'][$format]['waiting']++;
                } elseif ($state['kind'] === 'marker') {
                    $totals['formats'][$format]['markers']++;
                } else {
                    $totals['formats'][$format]['copies']++;
                    $totals['formats'][$format]['bytes_in'] += $picture['size'];
                    $totals['formats'][$format]['bytes_out'] += $state['size'];
                }
            }
        }
        return $totals;
    }

    /**
     * The names in a folder, sorted; none when it cannot be read.
     *
     * @param WriteInterface $media
     * @param string $folder
     * @return list<string>
     */
    private function entries(WriteInterface $media, string $folder): array
    {
        try {
            $paths = $media->getDriver()->readDirectory($media->getAbsolutePath($folder));
        } catch (\Throwable $e) {
            return [];
        }
        $names = [];
        foreach ($paths as $path) {
            $names[] = substr((string) $path, (int) strrpos((string) $path, '/') + 1);
        }
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * The real path of the media directory, without a slash at its end.
     *
     * @param WriteInterface $media
     * @return string
     */
    private function root(WriteInterface $media): string
    {
        return rtrim((string) $media->getDriver()->getRealPath($media->getAbsolutePath()), '/');
    }
}
