<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

/**
 * Remembers across processes that the binary passed its full check, in var/rustprism/binary_check.json,
 * so that a request does not hash the file and start it for its version again.
 *
 * What is kept is the mark of the files that passed (Model/Binary: path, size, times and inode of the
 * binary and of its pin, and the accepted version). A file that changed has another mark, so a kept
 * check never speaks for it. Only a passed check is kept; a failed one is done again.
 */
class BinaryCheck
{
    private const FILE = 'binary_check.json';

    /**
     * @param VarFile $varFile
     */
    public function __construct(private readonly VarFile $varFile)
    {
    }

    /**
     * Whether the files with this mark passed the full check before.
     *
     * @param string $mark
     * @return bool
     */
    public function passed(string $mark): bool
    {
        $kept = $this->varFile->read(self::FILE)['passed'] ?? null;
        return is_string($kept) && hash_equals($kept, $mark);
    }

    /**
     * Keeps that the files with this mark passed the full check.
     *
     * @param string $mark
     * @return void
     */
    public function keep(string $mark): void
    {
        $this->varFile->write(self::FILE, ['passed' => $mark]);
    }
}
