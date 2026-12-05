<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The three settings of the module, and the values that are fixed.
 *
 * Making copies is one shop-wide switch with its formats. Naming copies in pages is a second switch,
 * read for the store of the request.
 */
class Settings
{
    public const XML_PATH_ENABLED = 'rustprism/compression/enabled';
    public const XML_PATH_FORMATS = 'rustprism/compression/formats';
    public const XML_PATH_OUTPUT_ENABLED = 'rustprism/output/enabled';

    /** Every format the program writes, in the order a page offers them: the smaller one first. */
    public const FORMATS = ['avif', 'webp'];

    /** The media type a page states for a copy. */
    public const MIME = ['avif' => 'image/avif', 'webp' => 'image/webp'];

    /** The encoder quality of each format, 1 to 100. */
    public const QUALITY = ['avif' => 65, 'webp' => 80];

    /** A copy is kept only when it is at least this many percent smaller than its original. */
    public const MIN_SAVING_PERCENT = 10;

    /** The folder under the media directory that holds every copy and nothing else. */
    public const COPY_FOLDER = 'rustprism';

    /** Seconds one run of the background job may work. */
    public const BUDGET = 240.0;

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
     * Whether pages of the request's store name copies.
     *
     * @return bool
     */
    public function outputEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_OUTPUT_ENABLED, ScopeInterface::SCOPE_STORE);
    }
}
