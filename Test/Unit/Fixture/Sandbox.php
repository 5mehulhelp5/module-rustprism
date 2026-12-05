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
use Storeframe\Rustprism\Model\BinaryCheck;
use Storeframe\Rustprism\Model\VarFile;

/**
 * A temporary folder with a module folder (stand-in binary), a media folder and a var folder.
 */
class Sandbox
{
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
     * A filesystem on the real disk: the var directory is the sandbox's, every other one the machine's root.
     *
     * @return Filesystem
     */
    public function filesystem(): Filesystem
    {
        $root = new Write(new WriteFactory(new DriverPool()), new File(), '/');
        $var = new Write(new WriteFactory(new DriverPool()), new File(), $this->root . '/var');
        return new class ($root, $var) extends Filesystem {
            /**
             * @param Write $root
             * @param Write $var
             */
            public function __construct(private readonly Write $root, private readonly Write $var)
            {
            }

            /**
             * @inheritdoc
             */
            public function getDirectoryWrite($directoryCode, $driverCode = DriverPool::FILE)
            {
                return $directoryCode === DirectoryList::VAR_DIR ? $this->var : $this->root;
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
     * `vanish*` is reported written without a file, `poison*` kills the program, anything else is
     * written through a temporary name. It keeps its last arguments and input and the priority it ran
     * with next to itself, and counts its starts. A file `mode` next to it changes the whole answer:
     * `hang` (temporary files, then no answer), `crash` (temporary files, then killed by a signal),
     * `exit2`, `garbage`, `short` (one result too few), `scalars` (results that are numbers),
     * `noresults` (results that are no list), `list` (an answer that is a plain list).
     *
     * @param string $version what `--version` prints
     * @return Binary
     */
    public function binary(string $version = Binary::ACCEPTED_VERSION): Binary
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
            if (($argv[1] ?? '') !== 'convert') {
                fwrite(STDERR, "usage\n");
                exit(2);
            }
            $stat = (string) @file_get_contents('/proc/self/stat');
            file_put_contents(__DIR__ . '/last-nice', explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[16] ?? '');
            if ($mode === 'hang' || $mode === 'crash') {
                // as the program does mid-write: a temporary file per target, named with its own pid
                foreach (json_decode($input, true)['jobs'] as $n => $job) {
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
            foreach (json_decode($input, true)['jobs'] as $n => $job) {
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
                } elseif (str_starts_with($name, 'fail')) {
                    $result = ['source' => $job['source'], 'target' => $job['target'], 'status' => 'failed',
                        'reason' => 'decode'];
                } elseif (!str_starts_with($name, 'vanish')) {
                    $temp = dirname($job['target']) . '/.' . basename($job['target']) . '.' . getmypid() . '-' . $n . '.tmp';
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
                echo json_encode(['version' => '0.2.0', 'results' => 'none']), "\n";
                exit(0);
            }
            if ($mode === 'list') {
                echo json_encode([1, 2, 3]), "\n";
                exit(0);
            }
            echo json_encode(['version' => '0.2.0', 'results' => $results]), "\n";
            PHP;
        file_put_contents($file, str_replace('%VERSION%', $version, $script));
        chmod($file, 0755);
        file_put_contents($file . '.sha256', hash_file('sha256', $file) . "  rustprism-x86_64\n");
        return $this->binaryWithoutFile();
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
     * @return Binary
     */
    public function binaryWithoutFile(?array $niceFiles = null): Binary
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
            new BinaryCheck(new VarFile($this->filesystem())),
            'x86_64',
            $niceFiles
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
