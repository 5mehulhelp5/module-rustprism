<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Model\Clock;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\DriverInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\Url\ScopeInterface as UrlScopeInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * From a picture's URL to its path under the media directory, its file, and the path, URL and state of
 * a copy.
 *
 * A copy of `<path>` in a format lives at `optimized/<path>.<format>` under the media directory: one
 * folder for every copy, nothing next to originals, and the original's full name in the copy's, so
 * `a.jpg` and `a.png` have copies of their own.
 *
 * The files are all there is to know about a copy. It is good while it has content and is not older
 * than its original (the converter gives it the original's modification time). An empty file at the
 * copy's path is a marker: this original was tried and gets no copy. A copy or a marker older than
 * its original counts for nothing, and the background job makes it again.
 *
 * A URL is a media picture only when it starts with a base media URL of the request's store (secure or
 * plain; written in full, without its scheme, or from the root when the media host is the shop's host),
 * and what follows is a plain path. Anything unusual in it is not followed up: the picture is left alone.
 * One query is not unusual: the store code that Magento itself puts behind product pictures when store
 * codes are in URLs (`?___store=<code>`, and nothing else). It names the same file.
 */
class Locator implements ResetAfterRequestInterface
{
    /** A longer path is left alone. */
    public const MAX_PATH = 1024;

    /** What the program converts, by the name of the file. */
    private const EXTENSIONS = ['jpg', 'jpeg', 'png'];

    /**
     * First folders under the media directory whose pictures get no copies: Magento's temporary and
     * import folders, and the ones the web server does not hand out (a copy would be public).
     */
    private const EXCLUDED = ['tmp', 'captcha', 'import', 'importexport', 'downloadable', 'customer',
        'customer_address', 'custom_options'];

    /** A folder of this name is temporary wherever it lies. */
    private const TEMPORARY = 'tmp';

    /**
     * @var array<int|string, list<string>> the ways a media URL of a store can start, the longest first
     */
    private array $prefixes = [];

    /**
     * @var array<string, bool> whether a copy may be offered, by format and path, for this request
     */
    private array $offered = [];

    /**
     * @var array<string, int|null> the modification time of originals looked at for this request
     */
    private array $originals = [];

    /**
     * @var array<string, int> when a copy looked at for this request was written, by format and path
     */
    private array $written = [];

    /**
     * @var bool|null whether the quick format only stands in, once asked for this request
     */
    private ?bool $standIn = null;

    /**
     * @var DriverInterface|null the driver of the media directory
     */
    private ?DriverInterface $driver = null;

    /**
     * @var string the absolute path of the media directory, with a slash at its end
     */
    private string $root = '';

    /**
     * @param StoreManagerInterface $storeManager
     * @param Filesystem $filesystem
     * @param Settings $settings
     * @param Clock $clock
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly Filesystem $filesystem,
        private readonly Settings $settings,
        private readonly Clock $clock
    ) {
    }

    /**
     * @inheritdoc
     */
    public function _resetState(): void
    {
        $this->prefixes = [];
        $this->offered = [];
        $this->originals = [];
        $this->standIn = null;
        $this->written = [];
    }

    /**
     * The media picture a URL names, when it is one that gets copies.
     *
     * `path` is the media-relative path of the file, `prefix` the start of the URL up to the media
     * directory and `rest` what follows, both as they were written, without Magento's store code.
     *
     * @param string $url
     * @return array{path:string, prefix:string, rest:string}|null
     */
    public function fromUrl(string $url): ?array
    {
        $url = trim($url, " \t\n\r\f");
        $url = (string) preg_replace('~\?' . StoreManagerInterface::PARAM_NAME . '=[A-Za-z0-9_]+$~D', '', $url);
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
     * @return bool
     */
    public function eligible(string $path): bool
    {
        return $this->picture($path) && $this->plain($path) && !$this->excluded($path);
    }

    /**
     * Whether a name is the name of a picture the program converts.
     *
     * @param string $name a file name or a path
     * @return bool
     */
    public function picture(string $name): bool
    {
        $dot = strrpos($name, '.');
        return $dot !== false && in_array(strtolower(substr($name, $dot + 1)), self::EXTENSIONS, true);
    }

    /**
     * Whether a walk leaves out an entry of a folder: what excluded() and plain() say, for one name.
     *
     * @param string $name the name of the entry
     * @param bool $top whether the folder is the media directory itself
     * @return bool
     */
    public function skipped(string $name, bool $top): bool
    {
        return $name === self::TEMPORARY
            || ($top && ($name === Settings::COPY_FOLDER || in_array($name, self::EXCLUDED, true) || $name[0] === '-'))
            || preg_match('~[\x00-\x1f\x7f\\\\]~', $name) === 1
            || !mb_check_encoding($name, 'UTF-8');
    }

    /**
     * Whether a media-relative path lies in a folder whose pictures never get copies.
     *
     * @param string $path
     * @return bool
     */
    public function excluded(string $path): bool
    {
        $segments = explode('/', $path);
        return $segments[0] === Settings::COPY_FOLDER
            || in_array($segments[0], self::EXCLUDED, true)
            || in_array(self::TEMPORARY, $segments, true);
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
     * Whether a page may offer the copy of a picture.
     *
     * It may when the file is there, has content and is not older than the original. The quick format
     * that only stands in (Settings::standIn) may not any more when the best copy was written longer
     * ago than Settings::standInWait: a wait later the background job removes it. One look at the
     * copy, and one at the original when there is a copy; both are remembered for the request.
     *
     * @param string $path
     * @param string $format
     * @return bool
     */
    public function offered(string $path, string $format): bool
    {
        $key = $format . ' ' . $path;
        if (!isset($this->offered[$key]) && $format === Settings::FIRST_FORMAT && $this->retired($path)) {
            $this->offered[$key] = false;
        }
        if (!isset($this->offered[$key])) {
            $copy = $this->stat($this->copyPath($path, $format));
            $this->written[$key] = $copy['ctime'] ?? 0;
            $good = $copy !== null && $copy['size'] > 0;
            if ($good && !array_key_exists($path, $this->originals)) {
                $this->originals[$path] = $this->stat($path)['mtime'] ?? null;
            }
            $this->offered[$key] = $good && $this->originals[$path] !== null
                && $copy['mtime'] >= $this->originals[$path];
        }
        return $this->offered[$key];
    }

    /**
     * Whether the quick copy of a picture only stood in and is not named any more.
     *
     * So it is when the best copy may be offered and was written longer ago than one wait.
     *
     * @param string $path
     * @return bool
     */
    private function retired(string $path): bool
    {
        $this->standIn ??= $this->settings->standIn();
        return $this->standIn && $this->offered($path, Settings::FORMATS[0])
            && $this->written[Settings::FORMATS[0] . ' ' . $path]
                <= $this->clock->now() - $this->settings->standInWait();
    }

    /**
     * What is at the path of a copy for an original with this modification time.
     *
     * `copy`, `marker` (an empty file: tried, no copy), or null when there is nothing or it is older
     * than the original.
     *
     * @param string $path
     * @param string $format
     * @param int $mtime the original's modification time
     * @return array{kind:string, size:int, changed:int}|null `changed` is when the file was written
     */
    public function copyState(string $path, string $format, int $mtime): ?array
    {
        $copy = $this->stat($this->copyPath($path, $format));
        if ($copy === null || $copy['mtime'] < $mtime) {
            return null;
        }
        return ['kind' => $copy['size'] > 0 ? 'copy' : 'marker', 'size' => $copy['size'], 'changed' => $copy['ctime']];
    }

    /**
     * Removes what is at the path of a copy; true when something was removed.
     *
     * @param string $path
     * @param string $format
     * @return bool
     */
    public function drop(string $path, string $format): bool
    {
        $copy = $this->copyPath($path, $format);
        if ($this->stat($copy) === null) {
            return false;
        }
        try {
            $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->delete($copy);
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    /**
     * The size and modification time of a regular file under the media directory.
     *
     * Null when it is not there. The path is one this class found plain, or one a walk of the
     * directory gave: it is handed to the directory's driver as it is, which is one system call.
     *
     * @param string $path
     * @return array{size:int, mtime:int, ctime:int}|null
     */
    public function stat(string $path): ?array
    {
        try {
            if ($this->driver === null) {
                $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
                $this->root = rtrim($media->getAbsolutePath(), '/') . '/';
                $this->driver = $media->getDriver();
            }
            $stat = $this->driver->stat($this->root . $path);
        } catch (\Throwable $e) {
            return null;
        }
        if (((int) ($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        return ['size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime'], 'ctime' => (int) ($stat['ctime'] ?? 0)];
    }

    /**
     * The file a copy is written to, with its folder made.
     *
     * @param string $path
     * @param string $format
     * @return string absolute path
     */
    public function prepare(string $path, string $format): string
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $copy = $this->copyPath($path, $format);
        $media->create(substr($copy, 0, (int) strrpos($copy, '/')));
        return $media->getAbsolutePath($copy);
    }

    /**
     * Gives the copy that was just written the modification time of the original it was made from.
     *
     * False when there is no copy with content.
     *
     * @param string $path
     * @param string $format
     * @param int $mtime
     * @return bool
     */
    public function seal(string $path, string $format, int $mtime): bool
    {
        $copy = $this->copyPath($path, $format);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the copy was written by another process
        clearstatcache();
        if (($this->stat($copy)['size'] ?? 0) <= 0) {
            return false;
        }
        $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->touch($copy, $mtime);
        return true;
    }

    /**
     * Leaves the marker that an original was tried and gets no copy.
     *
     * The marker is an empty file at the copy's path, with the original's modification time.
     *
     * @param string $path
     * @param string $format
     * @param int $mtime
     * @return void
     */
    public function mark(string $path, string $format, int $mtime): void
    {
        $media = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $copy = $this->copyPath($path, $format);
        $media->writeFile($copy, '');
        $media->touch($copy, $mtime);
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
    public function plain(string $path): bool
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
     * None for a store that cannot say its base URLs (the store interface does not promise them; the
     * store model has them): no URL is a media picture then, and pages stay as they are.
     *
     * @return list<string>
     */
    private function prefixes(): array
    {
        $store = $this->storeManager->getStore();
        if (!$store instanceof UrlScopeInterface) {
            return [];
        }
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
