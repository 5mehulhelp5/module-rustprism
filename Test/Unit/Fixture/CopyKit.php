<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Converter;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Copy\SourceCheck;
use Storeframe\Rustprism\Model\Cores;

/**
 * The classes that make copies, joined over a sandbox, the table in memory and the stand-in program.
 */
class CopyKit
{
    /**
     * @var Sandbox
     */
    public Sandbox $sandbox;

    /**
     * @var MemoryWorkList
     */
    public MemoryWorkList $table;

    /**
     * @var FixedClock
     */
    public FixedClock $clock;

    /**
     * @var Settings
     */
    public Settings $settings;

    /**
     * @var Locator
     */
    public Locator $locator;

    /**
     * @var Binary
     */
    public Binary $binary;

    /**
     * @param array<string, mixed> $settings by path, over Shop::DEFAULTS
     * @param Binary|null $binary the stand-in program for null
     */
    public function __construct(array $settings = [], ?Binary $binary = null)
    {
        $this->sandbox = new Sandbox();
        $this->table = new MemoryWorkList();
        $this->clock = new FixedClock(2_000_000.0);
        $this->settings = Shop::settings($settings);
        $this->locator = new Locator(Shop::stores(), $this->sandbox->mediaFilesystem(), $this->settings);
        $this->binary = $binary ?? $this->sandbox->binary();
    }

    /**
     * The converter over these parts, on a machine of four cores.
     *
     * @return Converter
     */
    public function converter(): Converter
    {
        $cpuinfo = $this->sandbox->root . '/cpuinfo';
        file_put_contents($cpuinfo, str_repeat("processor\t: 0\nmodel name\t: test\n\n", 4));
        return new Converter($this->binary, $this->locator, $this->settings, $this->table, $this->clock, new Cores($cpuinfo));
    }

    /**
     * The check of originals over these parts.
     *
     * @return SourceCheck
     */
    public function sourceCheck(): SourceCheck
    {
        return new SourceCheck($this->locator, $this->table, $this->clock);
    }

    /**
     * Writes an original and puts its measured row in the table.
     *
     * @param string $path media-relative
     * @param string $format
     * @param array<string, mixed> $values of the row
     * @param string $content
     * @return array<string, mixed> the row
     */
    public function picture(string $path, string $format = 'webp', array $values = [], string $content = 'an original'): array
    {
        $file = $this->sandbox->media($path, $content, 1_900_000);
        $id = $this->table->seed($path, $format, $values + ['source_size' => filesize($file), 'source_mtime' => 1_900_000]);
        return $this->table->rows[$id];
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
        return $this->sandbox->root . '/media/rustprism/' . $path . '.' . $format;
    }

    /**
     * Writes the file of a copy.
     *
     * @param string $path
     * @param string $format
     * @param string $content
     * @return string
     */
    public function writeCopy(string $path, string $format = 'webp', string $content = 'an older copy'): string
    {
        return $this->sandbox->media('rustprism/' . $path . '.' . $format, $content);
    }
}
