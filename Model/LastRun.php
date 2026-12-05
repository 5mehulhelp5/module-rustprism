<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * The counts of the last process that handed pictures to the program, kept in var/rustprism for
 * `bin/magento rustprism:status`. Keeping them must never get in the way of a picture: a file that
 * cannot be written or read is ignored.
 */
class LastRun
{
    private const FILE = 'rustprism/last_run.json';

    private const COUNTS = ['asked', 'drawn', 'refused', 'failed', 'missing', 'by_core', 'errors'];

    /**
     * @var array<string, int|float> what this process added so far
     */
    private array $totals = [];

    /**
     * @param Filesystem $filesystem
     */
    public function __construct(private readonly Filesystem $filesystem)
    {
    }

    /**
     * Adds the counts of one batch to this process's totals and writes them.
     *
     * @param array $counts asked, drawn, refused, failed, missing, by_core, errors, seconds
     * @return void
     */
    public function add(array $counts): void
    {
        foreach (self::COUNTS as $name) {
            $this->totals[$name] = (int) ($this->totals[$name] ?? 0) + (int) ($counts[$name] ?? 0);
        }
        $seconds = (float) ($this->totals['seconds'] ?? 0) + (float) ($counts['seconds'] ?? 0);
        $this->totals['seconds'] = round($seconds, 4);
        try {
            $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->writeFile(
                self::FILE,
                (string) json_encode(['time' => gmdate('c')] + $this->totals)
            );
        } catch (\Exception $e) {
            return;
        }
    }

    /**
     * The totals of the process that wrote last; null when there are none or they cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        try {
            $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
            if (!$directory->isFile(self::FILE)) {
                return null;
            }
            $read = json_decode((string) $directory->readFile(self::FILE), true);
        } catch (\Exception $e) {
            return null;
        }
        return is_array($read) && isset($read['time']) ? $read : null;
    }
}
