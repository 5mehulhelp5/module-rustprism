<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The settings of the module, and the values that are fixed.
 *
 * Making copies is one shop-wide switch with its formats. Naming copies in pages, copies of background
 * pictures, lazy loading and priority for the main picture are switches of their own, read for the
 * store of the request.
 */
class Settings
{
    public const XML_PATH_ENABLED = 'rustprism/compression/enabled';
    public const XML_PATH_FORMATS = 'rustprism/compression/formats';
    public const XML_PATH_OUTPUT_ENABLED = 'rustprism/output/enabled';
    public const XML_PATH_LAZY = 'rustprism/output/lazy';
    public const XML_PATH_PRIORITY = 'rustprism/output/priority';
    public const XML_PATH_BACKGROUNDS = 'rustprism/output/backgrounds';
    public const XML_PATH_DIMENSIONS = 'rustprism/output/dimensions';
    public const XML_PATH_GALLERY = 'rustprism/output/gallery';

    /** Every format the program writes, in the order a page offers them: the smaller one first. */
    public const FORMATS = ['avif', 'webp'];

    /** The format that is quick to make: with several formats set, every picture gets this one first. */
    public const FIRST_FORMAT = 'webp';

    /** Magento's own setting: the seconds the page cache keeps a page. */
    private const XML_PATH_PAGE_CACHE_TTL = 'system/full_page_cache/ttl';

    private const DAY = 86400;

    /** The media type a page states for a copy. */
    public const MIME = ['avif' => 'image/avif', 'webp' => 'image/webp'];

    /** The encoder quality of each format, 1 to 100. */
    public const QUALITY = ['avif' => 65, 'webp' => 80];

    /** The percent a copy must be smaller than its original to be kept: 0 keeps every copy that is not larger. */
    public const MIN_SAVING_PERCENT = 0;

    /** The folder under the media directory that holds every copy and nothing else. */
    public const COPY_FOLDER = 'optimized';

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
     * Whether the quick format only stands in until a picture has its copy in the best format.
     *
     * It does when both are set: a page then names the best copy alone once it exists, and the
     * background job removes the stand-in when no kept page names it any more.
     *
     * @return bool
     */
    public function standIn(): bool
    {
        $formats = $this->formats();
        return in_array(self::FIRST_FORMAT, $formats, true) && in_array(self::FORMATS[0], $formats, true);
    }

    /**
     * The seconds a stand-in copy stays on disk after the best copy was written.
     *
     * As long as the page cache may keep a page, and a day at least.
     *
     * @return int
     */
    public function standInWait(): int
    {
        return max(self::DAY, (int) $this->scopeConfig->getValue(self::XML_PATH_PAGE_CACHE_TTL));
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
     * Whether pictures further down a page of the request's store load only when they come near.
     *
     * @return bool
     */
    public function lazyEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_LAZY, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Whether the main picture of a page of the request's store is loaded with priority.
     *
     * @return bool
     */
    public function priorityEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_PRIORITY, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Whether pages of the request's store offer copies of background pictures named in their styles.
     *
     * @return bool
     */
    public function backgroundsEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_BACKGROUNDS, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Whether the product gallery of a page of the request's store is offered the copies of its pictures.
     *
     * @return bool
     */
    public function galleryEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_GALLERY, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Whether pictures of a page of the request's store that state no size get their width and height.
     *
     * @return bool
     */
    public function dimensionsEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_DIMENSIONS, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Whether a setting that changes the `<img>` tags themselves, with or without copies, is on.
     *
     * @return bool
     */
    public function hintsEnabled(): bool
    {
        return $this->lazyEnabled() || $this->priorityEnabled() || $this->dimensionsEnabled();
    }
}
