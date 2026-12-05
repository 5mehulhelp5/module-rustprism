<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The settings of the AVIF and WebP copies and of naming them in pages.
 *
 * Making copies is one shop-wide switch with its own values. Naming copies in pages is a second switch,
 * read for the store of the request, so that it can be proven store by store.
 */
class Settings
{
    public const XML_PATH_ENABLED = 'rustprism/compression/enabled';
    public const XML_PATH_FORMATS = 'rustprism/compression/formats';
    public const XML_PATH_QUALITY = 'rustprism/compression/quality_';
    public const XML_PATH_ROOTS = 'rustprism/compression/roots';
    public const XML_PATH_ROW_CAP = 'rustprism/compression/row_cap';
    public const XML_PATH_THREADS = 'rustprism/compression/threads';
    public const XML_PATH_OUTPUT_ENABLED = 'rustprism/output/enabled';
    public const XML_PATH_OUTPUT_QUEUE = 'rustprism/output/queue';

    /** Every format the program writes, in the order a page offers them: the smaller one first. */
    public const FORMATS = ['avif', 'webp'];

    /** The media type a page states for a copy. */
    public const MIME = ['avif' => 'image/avif', 'webp' => 'image/webp'];

    /** The quality a format gets when the setting holds no usable number. */
    public const QUALITY = ['avif' => 65, 'webp' => 80];

    /** A copy is kept only when it is at least this many percent smaller than its original. */
    public const MIN_SAVING_PERCENT = 10;

    /** The folder under the media directory that holds every copy and nothing else. */
    public const COPY_FOLDER = 'rustprism';

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    /**
     * Whether copies are made.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * The formats to make and to offer, in the order of FORMATS.
     *
     * @return list<string>
     */
    public function formats(): array
    {
        $value = strtolower((string) $this->scopeConfig->getValue(self::XML_PATH_FORMATS));
        $chosen = array_map('trim', explode(',', $value));
        return array_values(array_intersect(self::FORMATS, $chosen));
    }

    /**
     * The encoder quality for a format, 1 to 100.
     *
     * @param string $format
     * @return int
     */
    public function quality(string $format): int
    {
        $value = trim((string) $this->scopeConfig->getValue(self::XML_PATH_QUALITY . $format));
        if (ctype_digit($value) && (int) $value >= 1 && (int) $value <= 100) {
            return (int) $value;
        }
        return self::QUALITY[$format] ?? 80;
    }

    /**
     * The folders under the media directory whose pictures get copies, without slashes at their ends.
     *
     * @return list<string>
     */
    public function roots(): array
    {
        $roots = [];
        foreach (preg_split('/[\s,]+/', (string) $this->scopeConfig->getValue(self::XML_PATH_ROOTS)) ?: [] as $root) {
            $root = trim($root, '/');
            if ($root !== '') {
                $roots[$root] = true;
            }
        }
        return array_keys($roots);
    }

    /**
     * The most rows the work list may hold; 0 for no limit.
     *
     * @return int
     */
    public function rowCap(): int
    {
        return max(0, (int) $this->scopeConfig->getValue(self::XML_PATH_ROW_CAP));
    }

    /**
     * Threads for making copies; 0 for half the processor cores.
     *
     * @return int
     */
    public function threads(): int
    {
        return max(0, (int) $this->scopeConfig->getValue(self::XML_PATH_THREADS));
    }

    /**
     * Whether pages of the request's store name copies.
     *
     * @return bool
     */
    public function outputEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_OUTPUT_ENABLED, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Whether pages of the request's store add the pictures they show to the work list.
     *
     * @return bool
     */
    public function queueFromPages(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_OUTPUT_QUEUE, ScopeInterface::SCOPE_STORE);
    }
}
