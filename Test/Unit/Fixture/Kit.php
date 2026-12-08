<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Converter;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Walker;
use Storeframe\Rustprism\Model\Cores;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\VarFile;

/**
 * The classes that make copies, joined over a sandbox and the stand-in program.
 */
class Kit
{
    /** The modification time pictures get here. */
    public const MTIME = 1_900_000;

    /**
     * @var Sandbox
     */
    public Sandbox $sandbox;

    /**
     * @var FixedClock
     */
    public FixedClock $clock;

    /**
     * @var MemoryLocks
     */
    public MemoryLocks $locks;

    /**
     * @var Locator
     */
    public Locator $locator;

    /**
     * @var Walker
     */
    public Walker $walker;

    /**
     * @var Binary
     */
    public Binary $binary;

    /**
     * @param Binary|null $binary the stand-in program for null
     */
    public function __construct(?Binary $binary = null)
    {
        $this->sandbox = new Sandbox();
        $this->clock = new FixedClock(2_000_000.0);
        $this->locks = new MemoryLocks();
        $this->locator = new Locator(Shop::stores(), $this->sandbox->mediaFilesystem(), Shop::settings(), $this->clock);
        $this->walker = new Walker($this->sandbox->mediaFilesystem(), $this->locator, $this->clock);
        $this->binary = $binary ?? $this->sandbox->binary();
    }

    /**
     * The converter over these parts, on a machine of that many cores.
     *
     * @param int $cores
     * @return Converter
     */
    public function converter(int $cores = 4): Converter
    {
        $cpuinfo = $this->sandbox->root . '/cpuinfo';
        file_put_contents($cpuinfo, str_repeat("processor\t: 0\nmodel name\t: test\n\n", $cores));
        return new Converter($this->binary, $this->locator, new Cores($cpuinfo));
    }

    /**
     * A run over these parts.
     *
     * @param array<string, mixed> $settings by path, over Shop::DEFAULTS
     * @param int $cores
     * @return Run
     */
    public function run(array $settings = [], int $cores = 4): Run
    {
        $filesystem = $this->sandbox->mediaFilesystem();
        return new Run(
            Shop::settings($settings),
            new Readiness(Shop::config($settings), $this->binary, $filesystem),
            $this->locks,
            $this->walker,
            $this->locator,
            $this->converter($cores),
            new VarFile($filesystem),
            $this->clock
        );
    }

    /**
     * Writes an original.
     *
     * @param string $path media-relative
     * @param int $mtime
     * @param string $content
     * @return string the path
     */
    public function picture(string $path, int $mtime = self::MTIME, string $content = 'an original'): string
    {
        $this->sandbox->media($path, $content, $mtime);
        return $path;
    }

    /**
     * The file of a copy.
     *
     * @param string $path
     * @param string $format
     * @return string
     */
    public function copy(string $path, string $format = 'webp'): string
    {
        return $this->sandbox->root . '/media/optimized/' . $path . '.' . $format;
    }

    /**
     * Writes the file of a copy; empty content makes a marker.
     *
     * @param string $path
     * @param string $format
     * @param string $content
     * @param int $mtime
     * @return string
     */
    public function writeCopy(
        string $path,
        string $format = 'webp',
        string $content = 'copy',
        int $mtime = self::MTIME
    ): string {
        return $this->sandbox->media('optimized/' . $path . '.' . $format, $content, $mtime);
    }

    /**
     * What is at the path of a copy: `copy`, `marker` or `none`, whatever its time.
     *
     * @param string $path
     * @param string $format
     * @return string
     */
    public function state(string $path, string $format = 'webp'): string
    {
        clearstatcache();
        $file = $this->copy($path, $format);
        return !is_file($file) ? 'none' : (filesize($file) > 0 ? 'copy' : 'marker');
    }

    /**
     * The JSON file of that name in var/rustprism, or null.
     *
     * @param string $name
     * @return array<string, mixed>|null
     */
    public function varFile(string $name): ?array
    {
        $file = $this->sandbox->root . '/var/rustprism/' . $name;
        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }
}
