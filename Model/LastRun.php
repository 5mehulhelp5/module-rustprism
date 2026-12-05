<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

/**
 * The counts of the last process that handed pictures to the program, kept in var/rustprism for
 * `bin/magento rustprism:status`. Keeping them must never get in the way of a picture: a file that
 * cannot be written or read is ignored (Model/VarFile).
 */
class LastRun
{
    private const FILE = 'last_run.json';

    private const COUNTS = ['asked', 'drawn', 'refused', 'failed', 'missing', 'by_core', 'errors'];

    /**
     * @var array<string, int|float> what this process added so far
     */
    private array $totals = [];

    /**
     * @param VarFile $varFile
     */
    public function __construct(private readonly VarFile $varFile)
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
        $this->varFile->write(self::FILE, ['time' => gmdate('c')] + $this->totals);
    }

    /**
     * The totals of the process that wrote last; null when there are none or they cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        $read = $this->varFile->read(self::FILE);
        return $read !== null && isset($read['time']) ? $read : null;
    }
}
