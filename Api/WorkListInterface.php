<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Api;

/**
 * The list of media pictures that get AVIF and WebP copies.
 *
 * A picture is named by its path under the media directory, for example `catalog/product/a/b/ab.jpg`.
 * Adding a picture asks for nothing to be done at once: a background job makes the copies.
 *
 * @api
 */
interface WorkListInterface
{
    public const STATE_NEW = 'new';
    public const STATE_DONE = 'done';
    public const STATE_SKIPPED = 'skipped';
    public const STATE_FAILED = 'failed';
    public const STATE_GONE = 'gone';

    /**
     * Adds pictures that are not in the list yet; pictures in the list stay as they are.
     *
     * Nothing is added above the configured number of rows. Only the paths are stored; no file is read.
     *
     * @param string[] $paths media-relative paths
     * @param string[]|null $formats `avif`, `webp`; null for the configured formats
     * @return int rows added
     */
    public function add(array $paths, ?array $formats = null): int;

    /**
     * What the list knows about pictures, read in one query.
     *
     * A copy may be named in a page only in the state `done`.
     *
     * @param string[] $paths media-relative paths
     * @param string[]|null $formats `avif`, `webp`; null for the configured formats
     * @return array<string, array<string, string>> state by path and format; unknown pictures are left out
     */
    public function states(array $paths, ?array $formats = null): array;
}
