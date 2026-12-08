<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\PathValidator;
use Magento\Framework\Filesystem\Directory\Read;
use Magento\Framework\Filesystem\Directory\Write;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Filesystem\DriverPool;
use Magento\Framework\Filesystem\File\ReadFactory;
use Magento\Framework\Filesystem\File\WriteFactory;
use Storeframe\Rustprism\Model\Binary;

/**
 * A temporary folder with a module folder (stand-in binary), a media folder and a var folder.
 *
 * It builds the framework's real directory objects, which is the coupling it has.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Sandbox
{
    /** The smallest files `getimagesize()` reads a type and a size from; none of them can be decoded. */
    private const PNG_HEAD = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR"
        . "\x00\x00\x02\x80\x00\x00\x01\xe0\x08\x02\x00\x00\x00";
    private const JPEG_HEAD = "\xff\xd8\xff\xc0\x00\x11\x08\x01\xe0\x02\x80\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";
    private const GIF_HEAD = "GIF89a\x80\x02\xe0\x01\x00\x00\x00";

    /**
     * @var string
     */
    public readonly string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/rustprism-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/module/bin', 0777, true);
        mkdir($this->root . '/media/catalog/product', 0777, true);
        mkdir($this->root . '/var', 0777, true);
    }

    /**
     * Removes the folder and everything in it.
     *
     * @return void
     */
    public function remove(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * Writes an original that has a readable header and no picture data.
     *
     * @param string $name file name under the originals folder
     * @param string $type 'jpeg', 'png', 'gif' or 'text'
     * @return string absolute path
     */
    public function original(string $name, string $type = 'jpeg'): string
    {
        $path = $this->root . '/media/catalog/product/' . $name;
        file_put_contents($path, match ($type) {
            'jpeg' => self::JPEG_HEAD,
            'png' => self::PNG_HEAD,
            'gif' => self::GIF_HEAD,
            default => 'not a picture',
        });
        return $path;
    }

    /**
     * A target path in the picture cache; its folder does not exist yet.
     *
     * @param string $folder
     * @param string $name
     * @return string
     */
    public function target(string $folder, string $name): string
    {
        return $this->root . '/media/catalog/product/cache/' . $folder . '/' . $name;
    }

    /**
     * A filesystem on the real disk whose every directory is the machine's root, as an image adapter
     * asks for it.
     *
     * @return Filesystem
     */
    public function filesystem(): Filesystem
    {
        $root = new Write(new WriteFactory(new DriverPool()), new File(), '/');
        return new class ($root) extends Filesystem {
            /**
             * @param Write $root
             */
            public function __construct(private readonly Write $root)
            {
            }

            /**
             * @inheritdoc
             */
            public function getDirectoryWrite($directoryCode, $driverCode = DriverPool::FILE)
            {
                return $this->root;
            }
        };
    }

    /**
     * A filesystem on the real disk whose media and var directories are the sandbox's, with the path
     * checks a directory has in a running shop.
     *
     * @return Filesystem
     */
    public function mediaFilesystem(): Filesystem
    {
        $driver = new File();
        $directories = [];
        $readOnly = [];
        foreach ([DirectoryList::MEDIA => 'media', DirectoryList::VAR_DIR => 'var'] as $code => $folder) {
            $directories[$code] = new Write(
                new WriteFactory(new DriverPool()),
                $driver,
                $this->root . '/' . $folder . '/',
                null,
                new PathValidator($driver)
            );
            $readOnly[$code] = new Read(
                new ReadFactory(new DriverPool()),
                $driver,
                $this->root . '/' . $folder . '/',
                new PathValidator($driver)
            );
        }
        return new class ($directories, $readOnly) extends Filesystem {
            /**
             * @param array<string, Write> $directories
             * @param array<string, Read> $readOnly what the framework hands out for reading: no driver, no writing
             */
            public function __construct(private readonly array $directories, private readonly array $readOnly)
            {
            }

            /**
             * @inheritdoc
             */
            public function getDirectoryWrite($directoryCode, $driverCode = DriverPool::FILE)
            {
                return $this->directories[$directoryCode];
            }

            /**
             * @inheritdoc
             */
            public function getDirectoryRead($directoryCode, $driverCode = DriverPool::FILE)
            {
                return $this->readOnly[$directoryCode];
            }
        };
    }

    /**
     * Writes a file under the media folder, with its folders.
     *
     * @param string $path media-relative
     * @param string $content
     * @param int|null $mtime
     * @return string absolute path
     */
    public function media(string $path, string $content = 'a picture', ?int $mtime = null): string
    {
        $file = $this->root . '/media/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        if (str_starts_with($path, 'optimized/')) {
            // the copy folder is the module's own in these tests, as after its first run
            touch($this->root . '/media/optimized/.rustprism');
        }
        file_put_contents($file, $content);
        if ($mtime !== null) {
            touch($file, $mtime);
        }
        clearstatcache(true, $file);
        return $file;
    }

    /**
     * Installs the stand-in binary with a matching pin and returns the locator for it.
     *
     * The stand-in is a script with the program's interface: `--version`, and `convert` with a job list
     * on standard input, answered with one result per job. The name of the original decides the result:
     * `notsmaller*` is not smaller, `refuse-<reason>.*` is refused with that reason, `fail*` fails,
     * `nowrite*` fails because the copy could not be written,
     * `vanish*` is reported written without a file, `poison*` kills the program, anything else is
     * written through a temporary name. It keeps its last arguments and input and the priority it ran
     * with next to itself, and counts its starts. A file `mode` next to it changes the whole answer:
     * `hang` (temporary files, then no answer), `crash` (temporary files, then killed by a signal),
     * `exit2`, `garbage`, `short` (one result too few), `scalars` (results that are numbers),
     * `noresults` (results that are no list), `list` (an answer that is a plain list), `otherversion`
     * (an answer that names another version).
     *
     * Started with `draw` it answers one result per size, decided by the name of the target: `refuse*`
     * is refused, `fail*` fails, `vanish*` is reported drawn without a file, anything else is written
     * with mode 0600. The modes change that answer too; `hang` and `crash` leave a temporary file per
     * target first.
     *
     * @param string $version what `--version` prints
     * @param float|null $drawTimeout seconds a list of sizes may take, instead of the real limits
     * @return Binary
     */
    public function binary(string $version = Binary::ACCEPTED_VERSION, ?float $drawTimeout = null): Binary
    {
        $file = $this->root . '/module/bin/rustprism-x86_64';
        $script = <<<'PHP'
            #!/usr/bin/env php
            <?php
            if (($argv[1] ?? '') === '--version') {
                file_put_contents(__DIR__ . '/versions', 'x', FILE_APPEND);
                echo '%VERSION%', "\n";
                exit(0);
            }
            $input = stream_get_contents(STDIN);
            file_put_contents(__DIR__ . '/last-args.json', json_encode(array_slice($argv, 1)));
            file_put_contents(__DIR__ . '/last-input.json', $input);
            file_put_contents(__DIR__ . '/runs', 'x', FILE_APPEND);
            $mode = is_file(__DIR__ . '/mode') ? trim(file_get_contents(__DIR__ . '/mode')) : '';
            $draw = ($argv[1] ?? '') === 'draw';
            if (($argv[1] ?? '') !== 'convert' && !$draw) {
                fwrite(STDERR, "usage\n");
                exit(2);
            }
            // one entry per file asked for, whatever the mode
            $asked = [];
            foreach (json_decode($input, true)['jobs'] as $job) {
                foreach ($draw ? $job['sizes'] : [$job] as $size) {
                    $asked[] = ['source' => $job['source']] + $size;
                }
            }
            $stat = (string) @file_get_contents('/proc/self/stat');
            $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
            file_put_contents(__DIR__ . '/last-nice', $fields[16] ?? '');
            if ($mode === 'hang' || $mode === 'crash') {
                // as the program does mid-write: a temporary file per target, named with its own pid
                foreach ($asked as $n => $job) {
                    $temp = dirname($job['target']) . '/.' . basename($job['target']) . '.' . getmypid()
                        . '-' . $n . '.tmp';
                    file_put_contents($temp, 'half a picture');
                }
                if ($mode === 'crash') {
                    posix_kill(getmypid(), 11);
                }
                sleep(120);
            }
            if ($mode === 'exit2') {
                fwrite(STDERR, "rustprism: job list unreadable\n");
                exit(2);
            }
            if ($mode === 'garbage') {
                echo 'not json';
                exit(0);
            }
            $results = [];
            foreach ($draw ? $asked : [] as $job) {
                $result = ['source' => $job['source'], 'target' => $job['target'], 'status' => 'ok'];
                $name = basename($job['target']);
                if (str_starts_with($name, 'refuse')) {
                    $result = ['status' => 'refused', 'reason' => 'palette'] + $result;
                } elseif (str_starts_with($name, 'fail')) {
                    $result = ['status' => 'failed', 'reason' => 'decode'] + $result;
                } elseif (!str_starts_with($name, 'vanish')) {
                    file_put_contents($job['target'], 'drawn by the program');
                    chmod($job['target'], 0600);
                }
                $results[] = $result;
            }
            foreach ($draw ? [] : $asked as $n => $job) {
                $name = basename($job['source']);
                if (str_starts_with($name, 'poison')) {
                    posix_kill(getmypid(), 11);
                }
                $in = (int) @filesize($job['source']);
                $result = ['source' => $job['source'], 'target' => $job['target'], 'status' => 'ok',
                    'bytes_in' => $in, 'bytes_out' => 4, 'width' => 48, 'height' => 32];
                if (str_starts_with($name, 'notsmaller')) {
                    $result = ['status' => 'not_smaller', 'bytes_out' => $in] + $result;
                } elseif (preg_match('/^refuse-([a-z_:]+)\./', $name, $m)) {
                    $result = ['source' => $job['source'], 'target' => $job['target'], 'status' => 'refused',
                        'reason' => $m[1]];
                } elseif (str_starts_with($name, 'nowrite')) {
                    $result = ['source' => $job['source'], 'target' => $job['target'], 'status' => 'failed',
                        'reason' => 'write: No space left on device (os error 28)'];
                } elseif (str_starts_with($name, 'fail')) {
                    $result = ['source' => $job['source'], 'target' => $job['target'], 'status' => 'failed',
                        'reason' => 'decode'];
                } elseif (!str_starts_with($name, 'vanish')) {
                    $temp = dirname($job['target']) . '/.' . basename($job['target']) . '.' . getmypid()
                        . '-' . $n . '.tmp';
                    file_put_contents($temp, 'copy');
                    rename($temp, $job['target']);
                }
                $results[] = $result;
            }
            if ($mode === 'short') {
                array_pop($results);
            }
            if ($mode === 'scalars') {
                $results = array_fill(0, count($results), 7);
            }
            if ($mode === 'noresults') {
                echo json_encode(['version' => '%ANSWERS%', 'results' => 'none']), "\n";
                exit(0);
            }
            if ($mode === 'list') {
                echo json_encode([1, 2, 3]), "\n";
                exit(0);
            }
            $answers = $mode === 'otherversion' ? '9.9.9' : '%ANSWERS%';
            echo json_encode(['version' => $answers, 'results' => $results]), "\n";
            PHP;
        $answers = substr(Binary::ACCEPTED_VERSION, strlen('rustprism '));
        file_put_contents($file, str_replace(['%VERSION%', '%ANSWERS%'], [$version, $answers], $script));
        chmod($file, 0755);
        file_put_contents($file . '.sha256', hash_file('sha256', $file) . "  rustprism-x86_64\n");
        return $this->binaryWithoutFile(null, $drawTimeout);
    }

    /**
     * Installs a real build of the program with a matching pin and returns the locator for it.
     *
     * @param string $file a rustprism binary for this machine
     * @return Binary
     */
    public function realBinary(string $file): Binary
    {
        $installed = $this->root . '/module/bin/rustprism-x86_64';
        copy($file, $installed);
        chmod($installed, 0755);
        file_put_contents($installed . '.sha256', hash_file('sha256', $installed) . "  rustprism-x86_64\n");
        return $this->binaryWithoutFile();
    }

    /**
     * The locator over the module folder as it is (no binary unless one was installed).
     *
     * @param list<string>|null $niceFiles where the low-priority starter is looked for, instead of the usual places
     * @param float|null $drawTimeout seconds a list of sizes may take, instead of the real limits
     * @return Binary
     */
    public function binaryWithoutFile(?array $niceFiles = null, ?float $drawTimeout = null): Binary
    {
        $registrar = new class ($this->root . '/module') extends ComponentRegistrar {
            /**
             * @param string $path
             */
            public function __construct(private readonly string $path)
            {
            }

            /**
             * @inheritdoc
             */
            public function getPath($type, $componentName)
            {
                return $this->path;
            }
        };
        return new Binary(
            $registrar,
            'x86_64',
            $niceFiles,
            $drawTimeout
        );
    }

    /**
     * Sets how the stand-in answers the next job lists ('' for its normal answer).
     *
     * @param string $mode
     * @return void
     */
    public function binaryMode(string $mode): void
    {
        file_put_contents($this->root . '/module/bin/mode', $mode);
    }

    /**
     * The job list the stand-in received last, decoded.
     *
     * @return array
     */
    public function lastInput(): array
    {
        return json_decode((string) file_get_contents($this->root . '/module/bin/last-input.json'), true);
    }

    /**
     * The arguments the stand-in received last.
     *
     * @return array
     */
    public function lastArgs(): array
    {
        return json_decode((string) file_get_contents($this->root . '/module/bin/last-args.json'), true);
    }

    /**
     * The nice value the stand-in ran with last.
     *
     * @return int
     */
    public function lastNice(): int
    {
        return (int) file_get_contents($this->root . '/module/bin/last-nice');
    }

    /**
     * How often the stand-in was started for its version.
     *
     * @return int
     */
    public function versionRuns(): int
    {
        $file = $this->root . '/module/bin/versions';
        return is_file($file) ? strlen((string) file_get_contents($file)) : 0;
    }

    /**
     * How many job lists the stand-in has received.
     *
     * @return int
     */
    public function binaryRuns(): int
    {
        $file = $this->root . '/module/bin/runs';
        return is_file($file) ? strlen((string) file_get_contents($file)) : 0;
    }
}
