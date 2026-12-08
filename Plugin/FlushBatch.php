<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Plugin;

use Magento\MediaStorage\Service\ImageResize;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Image\Gate;

/**
 * Around the resize service: opens the batch its image factory records into, and has the recorded
 * pictures made before the caller hears about their original.
 *
 * While the setting is off the service is called and its answer handed on, untouched: no batch is
 * opened, so its image factory is the framework's. With the setting on, what the caller sees stays the
 * service's: the same values, keys, order and errors; with nothing recorded (no usable binary, every
 * file already there) each original passes straight through.
 */
class FlushBatch
{
    /** Originals of the resize command drawn in one run of the program. */
    public const ORIGINALS_PER_FLUSH = 16;

    /**
     * @param Batch $batch
     * @param Gate $gate
     */
    public function __construct(private readonly Batch $batch, private readonly Gate $gate)
    {
    }

    /**
     * One original (first request of a missing picture, one queue message).
     *
     * The pictures are made when the service is done; an error of the framework's own drawing is then
     * thrown from here, as the service would have thrown it. When the service itself throws, what was
     * recorded is dropped. Either way the batch is empty afterwards, so nothing reaches a later call
     * on the same service object.
     *
     * @param ImageResize $subject
     * @param callable $proceed
     * @param string $originalImageName
     * @param bool $skipHiddenImages
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundResizeFromImageName(
        ImageResize $subject,
        callable $proceed,
        string $originalImageName,
        bool $skipHiddenImages = false
    ) {
        if (!$this->gate->enabled()) {
            return $proceed($originalImageName, $skipHiddenImages);
        }
        $this->batch->begin();
        try {
            $result = $proceed($originalImageName, $skipHiddenImages);
            $failures = $this->batch->flush();
        } finally {
            $this->batch->discard();
            $this->batch->end();
        }
        if ($failures) {
            throw reset($failures);
        }
        return $result;
    }

    /**
     * Every original (the resize command): the service's own generator while the setting is off.
     *
     * @param ImageResize $subject
     * @param callable $proceed
     * @param array|null $themes
     * @param bool $skipHiddenImages
     * @return \Generator
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundResizeFromThemes(
        ImageResize $subject,
        callable $proceed,
        ?array $themes = null,
        bool $skipHiddenImages = false
    ): \Generator {
        if (!$this->gate->enabled()) {
            return $proceed($themes, $skipHiddenImages);
        }
        return $this->batched($proceed, $themes, $skipHiddenImages);
    }

    /**
     * Every original with the batch open.
     *
     * The service yields once per original, the count as value and the file name with an error text
     * as key. An original that recorded nothing is passed on at once. Otherwise originals are held
     * until a set number is reached or the service is done, their pictures are made in one run of the
     * program, and they are passed on in their order; an error of the framework's drawing is put in
     * the key of its own original, where the service reports its errors, and the run goes on. Whatever
     * is still recorded when the caller stops or the service throws is dropped.
     *
     * @param callable $proceed
     * @param array|null $themes
     * @param bool $skipHiddenImages
     * @return \Generator
     */
    private function batched(callable $proceed, ?array $themes, bool $skipHiddenImages): \Generator
    {
        $this->batch->begin();
        try {
            $held = [];
            foreach ($proceed($themes, $skipHiddenImages) as $key => $count) {
                $original = $this->batch->endOriginal();
                if ($original === null && !$held) {
                    yield $key => $count;
                    continue;
                }
                $held[] = [$key, $count, $original];
                if (count($held) >= self::ORIGINALS_PER_FLUSH) {
                    yield from $this->release($held);
                    $held = [];
                }
            }
            yield from $this->release($held);
        } finally {
            $this->batch->discard();
            $this->batch->end();
        }
    }

    /**
     * Makes the pictures of the held originals and passes the originals on.
     *
     * @param array $held per original: key, value and original number
     * @return \Generator
     */
    private function release(array $held): \Generator
    {
        if (!$held) {
            return;
        }
        $failures = $this->batch->flush();
        foreach ($held as [$key, $count, $original]) {
            if ($original !== null && isset($failures[$original])
                && is_array($key) && ($key['error'] ?? '') === ''
            ) {
                $key['error'] = $failures[$original]->getMessage();
            }
            yield $key => $count;
        }
    }
}
