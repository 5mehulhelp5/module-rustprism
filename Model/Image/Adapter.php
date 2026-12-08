<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Image;

use Magento\Framework\Image\Adapter\AbstractAdapter;

/**
 * An image adapter that draws nothing.
 *
 * It keeps what the framework's adapters keep (the opened file with its type and size, read from the
 * file's header, and the rules set on it), and its save() does what theirs do first, the destination
 * folder, and then nothing: the picture at that path was written by the rustprism program. Model/Batch
 * calls save() once for every file the program made, on the instance the object manager built, so
 * every plugin declared on the image adapter's save() runs for that file as it does after a picture
 * drawn in PHP.
 */
class Adapter extends AbstractAdapter
{
    /**
     * Takes the file without decoding it; its type and size come from its header when asked for.
     *
     * @param string $filename
     * @return void
     */
    public function open($filename)
    {
        $this->_fileName = $filename;
        $this->_fileType = null;
        $this->_fileMimeType = null;
        $this->_imageSrcWidth = null;
        $this->_imageSrcHeight = null;
        $this->getMimeType();
        $this->_getFileAttributes();
    }

    /**
     * Makes the destination folder as every adapter's save() does; the file is the program's.
     *
     * @param null|string $destination
     * @param null|string $newName
     * @return void
     */
    public function save($destination = null, $newName = null)
    {
        $this->_prepareDestination($destination, $newName);
    }

    /**
     * Makes the folder of a target path, as save() would, before the program writes into it.
     *
     * @param string $target
     * @return void
     * @throws \DomainException when the folder cannot be made
     */
    public function makeFolder(string $target): void
    {
        $this->_prepareDestination($target);
    }

    /**
     * The rules set on this adapter, as the framework's GD adapter reads them when it draws.
     *
     * @return array{keep_aspect_ratio:bool, keep_frame:bool, keep_transparency:bool, constrain_only:bool,
     *     background:array<int, int>|null, quality:int|null}
     */
    public function rules(): array
    {
        return [
            'keep_aspect_ratio' => (bool) $this->_keepAspectRatio,
            'keep_frame' => (bool) $this->_keepFrame,
            'keep_transparency' => (bool) $this->_keepTransparency,
            'constrain_only' => (bool) $this->_constrainOnly,
            'background' => is_array($this->_backgroundColor) ? array_values($this->_backgroundColor) : null,
            'quality' => $this->_quality === null ? null : (int) $this->_quality,
        ];
    }

    /**
     * Nothing to check: this adapter needs no image library.
     *
     * @return void
     */
    public function checkDependencies() //phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
    {
    }

    /**
     * Nothing is drawn here; the size asked for is kept by the recording image.
     *
     * @param null|int $width
     * @param null|int $height
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function resize($width = null, $height = null) //phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
    {
    }

    /**
     * @inheritdoc
     */
    public function getImage()
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * @inheritdoc
     */
    public function rotate($angle)
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * @inheritdoc
     */
    public function crop($top = 0, $left = 0, $right = 0, $bottom = 0)
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * @inheritdoc
     */
    public function watermark($imagePath, $positionX = 0, $positionY = 0, $opacity = 30, $tile = false)
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * @inheritdoc
     */
    public function createPngFromString($text, $font = '')
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * @inheritdoc
     */
    public function refreshImageDimensions()
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * @inheritdoc
     */
    public function getColorAt($x, $y)
    {
        throw $this->drawsNothing(__FUNCTION__);
    }

    /**
     * The error of a call that needs pixels.
     *
     * @param string $method
     * @return \LogicException
     */
    private function drawsNothing(string $method): \LogicException
    {
        return new \LogicException(
            sprintf('%s::%s() is not available: this adapter draws nothing.', self::class, $method)
        );
    }
}
