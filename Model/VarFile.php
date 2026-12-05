<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * The module's small JSON files in var/rustprism.
 *
 * A file is written under a temporary name and renamed into place, so a reader sees the old file or
 * the new one and never a part of one. Nothing here may get in the way of the work: a file that
 * cannot be written or read is ignored, whatever the reason.
 */
class VarFile
{
    private const FOLDER = 'rustprism/';

    /**
     * @param Filesystem $filesystem
     */
    public function __construct(private readonly Filesystem $filesystem)
    {
    }

    /**
     * Replaces the file with the data.
     *
     * @param string $name file name in var/rustprism
     * @param array $data
     * @return void
     */
    public function write(string $name, array $data): void
    {
        $temporary = null;
        try {
            $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
            $content = json_encode($data, JSON_THROW_ON_ERROR);
            $temporary = self::FOLDER . '.' . $name . '.' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.tmp';
            $directory->writeFile($temporary, $content);
            $directory->renameFile($temporary, self::FOLDER . $name);
        } catch (\Throwable $e) {
            $this->remove($temporary);
        }
    }

    /**
     * The data of the file; null when it is not there or cannot be read as a JSON object.
     *
     * @param string $name file name in var/rustprism
     * @return array|null
     */
    public function read(string $name): ?array
    {
        try {
            $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
            if (!$directory->isFile(self::FOLDER . $name)) {
                return null;
            }
            $read = json_decode((string) $directory->readFile(self::FOLDER . $name), true);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($read) ? $read : null;
    }

    /**
     * Removes the file when it is there; failing to is ignored.
     *
     * @param string $name file name in var/rustprism
     * @return void
     */
    public function delete(string $name): void
    {
        $this->remove(self::FOLDER . $name);
    }

    /**
     * Removes a temporary file that was left; failing to is ignored.
     *
     * @param string|null $temporary
     * @return void
     */
    private function remove(?string $temporary): void
    {
        if ($temporary === null) {
            return;
        }
        try {
            $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
            if ($directory->isFile($temporary)) {
                $directory->delete($temporary);
            }
        } catch (\Throwable $e) {
            return;
        }
    }
}
