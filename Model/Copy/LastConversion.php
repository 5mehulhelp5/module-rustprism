<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Model\VarFile;

/**
 * What the last run over the work list did, kept in var/rustprism for `bin/magento rustprism:status`.
 * A file that cannot be written or read is ignored (Model/VarFile).
 */
class LastConversion
{
    private const FILE = 'last_convert.json';

    /**
     * @param VarFile $varFile
     */
    public function __construct(private readonly VarFile $varFile)
    {
    }

    /**
     * Keeps the result of a run.
     *
     * @param array<string, mixed> $result
     * @return void
     */
    public function write(array $result): void
    {
        $this->varFile->write(self::FILE, ['time' => gmdate('c')] + $result);
    }

    /**
     * The result of the last run; null when there is none or it cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        $read = $this->varFile->read(self::FILE);
        return $read !== null && isset($read['time']) ? $read : null;
    }
}
