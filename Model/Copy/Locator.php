<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * From a picture's URL to its path under the media directory, its file, and the path and URL of a copy.
 *
 * A copy of `<path>` in a format lives at `rustprism/<path>.<format>` under the media directory: one
 * folder for every copy, nothing next to originals, and the original's full name in the copy's, so
 * `a.jpg` and `a.png` have copies of their own.
 *
 * A URL is a media picture only when it starts with a base media URL of the request's store (secure or
 * plain; written in full, without its scheme, or from the root when the media host is the shop's host),
 * and what follows is a plain path. Anything unusual in it is not followed up: the picture is left alone.
 */
class Locator
{
    /** The longest path a row holds. */
    private const MAX_PATH = 1024;

    /** What the program converts, by the name of the file. */
    private const EXTENSIONS = ['jpg', 'jpeg', 'png'];

    /** First folders under the media directory that never hold pictures of pages. */
    private const EXCLUDED = ['tmp', 'captcha', 'import', 'downloadable'];

    /**
     * @var array<int|string, list<string>> the ways a media URL of a store can start, the longest first
     */
    private array $prefixes = [];

    /**
     * @param StoreManagerInterface $storeManager
     * @param Filesystem $filesystem
     * @param Settings $settings
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly Filesystem $filesystem,
        private readonly Settings $settings
    ) {
    }

    /**
     * The media picture a URL names, when it is one that gets copies.
     *
     * `path` is the media-relative path of the file, `prefix` the start of the URL up to the media
     * directory and `rest` what follows, both as they were written.
     *
     * @param string $url
     * @return array{path:string, prefix:string, rest:string}|null
     */
    public function fromUrl(string $url): ?array
    {
        $url = trim($url, " \t\n\r\f");
        if ($url === '' || !preg_match('~^[A-Za-z0-9._\~%+@/:-]+$~', $url)) {
            return null;
        }
        $compared = $url;
        if (preg_match('~^(?:https?:)?//[^/]+~i', $url, $origin)) {
            $compared = strtolower($origin[0]) . substr($url, strlen($origin[0]));
        }
        foreach ($this->prefixes() as $prefix) {
            if (!str_starts_with($compared, $prefix)) {
                continue;
            }
            $rest = substr($url, strlen($prefix));
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the path of a URL, checked in full below
            $path = rawurldecode($rest);
            if (!$this->eligible($path)) {
                return null;
            }
            return ['path' => $path, 'prefix' => substr($url, 0, strlen($prefix)), 'rest' => $rest];
        }
        return null;
    }

    /**
     * The URL of a copy, written the way the original's URL was.
     *
     * @param array{path:string,prefix:string,rest:string} $located what fromUrl() answered
     * @param string $format
     * @return string
     */
    public function copyUrl(array $located, string $format): string
    {
        return $located['prefix'] . Settings::COPY_FOLDER . '/' . $located['rest'] . '.' . $format;
    }

    /**
     * Whether a media-relative path is a picture that gets copies.
     *
     * @param string $path
     * @param bool $underRoots false leaves the configured folders out of the question (a path named by hand)
     * @return bool
     */
    public function eligible(string $path, bool $underRoots = true): bool
    {
        if (!$this->plain($path) || $this->excluded($path)) {
            return false;
        }
        $dot = strrpos($path, '.');
        if ($dot === false || !in_array(strtolower(substr($path, $dot + 1)), self::EXTENSIONS, true)) {
            return false;
        }
        if (!$underRoots) {
            return true;
        }
        foreach ($this->settings->roots() as $root) {
            if (str_starts_with($path, $root . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a media-relative folder is one whose pictures never get copies.
     *
     * @param string $path
     * @return bool
     */
    public function excluded(string $path): bool
    {
        $segments = explode('/', $path);
        $first = $segments[0];
        return $first === Settings::COPY_FOLDER
            || in_array($first, self::EXCLUDED, true)
            || str_starts_with($first, 'customer')
            || in_array('tmp', $segments, true);
    }

    /**
     * The media-relative path of a copy.
     *
     * @param string $path
     * @param string $format
     * @return string
     */
    public function copyPath(string $path, string $format): string
    {
        return Settings::COPY_FOLDER . '/' . $path . '.' . $format;
    }

    /**
     * The file of a copy.
     *
     * @param string $path
     * @param string $format
     * @return string absolute path
     */
    public function copyFile(string $path, string $format): string
    {
        return $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)
            ->getAbsolutePath($this->copyPath($path, $format));
    }

    /**
     * Makes the folder the copies of a picture are written to.
     *
     * @param string $path
     * @return void
     */
    public function prepare(string $path): void
    {
        $copy = $this->copyPath($path, Settings::FORMATS[0]);
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->create(substr($copy, 0, (int) strrpos($copy, '/')));
    }

    /**
     * Whether the file of a copy is there.
     *
     * @param string $path
     * @param string $format
     * @return bool
     */
    public function hasCopy(string $path, string $format): bool
    {
        return $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->isFile($this->copyPath($path, $format));
    }

    /**
     * Removes the file of a copy when there is one.
     *
     * @param string $path
     * @param string $format
     * @return void
     */
    public function removeCopy(string $path, string $format): void
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $copy = $this->copyPath($path, $format);
        if ($media->isFile($copy)) {
            $media->delete($copy);
        }
    }

    /**
     * The original of a path: a regular file that really lies inside the media directory.
     *
     * A link that leads out of the media directory is not an original. The media directory itself may
     * be a link.
     *
     * @param string $path
     * @return array{file:string, size:int, mtime:int}|null
     */
    public function source(string $path): ?array
    {
        if (!$this->plain($path)) {
            return null;
        }
        try {
            // the directory for writing is the one that also hands out its driver
            $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
            if (!$media->isFile($path)) {
                return null;
            }
            $driver = $media->getDriver();
            $file = $media->getAbsolutePath($path);
            $root = $driver->getRealPath($media->getAbsolutePath());
            $real = $driver->getRealPath($file);
            if (!is_string($root) || !is_string($real) || !str_starts_with($real, rtrim($root, '/') . '/')) {
                return null;
            }
            $stat = $media->stat($path);
            return ['file' => $file, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether a path is a plain relative path: segments of ordinary characters, none of them a step up.
     *
     * @param string $path
     * @return bool
     */
    private function plain(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_PATH || $path[0] === '-'
            || preg_match('~[\x00-\x1f\x7f\\\\]~', $path) || !mb_check_encoding($path, 'UTF-8')) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }

    /**
     * The ways a media URL of the request's store can start, the longest first.
     *
     * @return list<string>
     */
    private function prefixes(): array
    {
        $store = $this->storeManager->getStore();
        $id = (string) $store->getId();
        if (isset($this->prefixes[$id])) {
            return $this->prefixes[$id];
        }
        $prefixes = [];
        foreach ([true, false] as $secure) {
            $media = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, $secure);
            if (!preg_match('~^(https?:)(//[^/]+)(/[A-Za-z0-9._\~%+@/-]*)$~i', $media, $m)) {
                continue;
            }
            $host = strtolower($m[2]);
            $path = rtrim($m[3], '/') . '/';
            $prefixes[strtolower($m[1]) . $host . $path] = true;
            $prefixes[$host . $path] = true;
            $web = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $secure);
            if (preg_match('~^https?:(//[^/]+)~i', $web, $w) && strtolower($w[1]) === $host) {
                $prefixes[$path] = true;
            }
        }
        $prefixes = array_map('strval', array_keys($prefixes));
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return $this->prefixes[$id] = $prefixes;
    }
}
