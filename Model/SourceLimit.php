<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

/**
 * The most pixels an original may have for the program to draw it, so that the program never draws a
 * picture the framework's GD adapter would have refused to open.
 *
 * That adapter refuses a file before decoding when PHP's memory in use plus what it estimates for the
 * picture is more than PHP's memory_limit; the estimate is (width x height x bits x channels / 8 +
 * 64 KiB) x 1.65. The cap is the largest pixel count that passes that same test with the largest
 * values the adapter assumes, 8 bits and 4 channels. A JPEG has 3 channels, so one between the cap
 * and a third above it is handed to the framework although the framework draws it: the cap errs to
 * the framework's side. Without a memory_limit the adapter refuses nothing, and there is no cap from
 * here; the program keeps its own.
 */
class SourceLimit
{
    private const CHANNELS = 4;

    /**
     * @param string|null $memoryLimit PHP's memory_limit setting; a value is for tests
     * @param int|null $memoryUsed bytes in use; a value is for tests
     */
    public function __construct(
        private readonly ?string $memoryLimit = null,
        private readonly ?int $memoryUsed = null
    ) {
    }

    /**
     * The cap in pixels; null when PHP has no memory limit.
     *
     * @return int|null
     */
    public function pixels(): ?int
    {
        $limit = $this->bytes($this->memoryLimit ?? (string) ini_get('memory_limit'));
        if ($limit === -1) {
            return null;
        }
        $free = $limit - ($this->memoryUsed ?? memory_get_usage(true));
        $pixels = (int) floor(($free / 1.65 - 2 ** 16) / self::CHANNELS);
        while ($pixels > 0 && $this->needed($pixels) > $free) {
            $pixels--;
        }
        return max(0, $pixels);
    }

    /**
     * The adapter's estimate for a picture of that many pixels.
     *
     * @param int $pixels
     * @return float
     */
    private function needed(int $pixels): float
    {
        return round(($pixels * 8 * self::CHANNELS / 8 + 2 ** 16) * 1.65);
    }

    /**
     * A memory setting in bytes, read the way the adapter reads it.
     *
     * @param string $value
     * @return int
     */
    private function bytes(string $value): int
    {
        if (stripos($value, 'G') !== false) {
            return (int) $value * 1024 ** 3;
        }
        if (stripos($value, 'M') !== false) {
            return (int) $value * 1024 * 1024;
        }
        if (stripos($value, 'K') !== false) {
            return (int) $value * 1024;
        }
        return (int) $value;
    }
}
