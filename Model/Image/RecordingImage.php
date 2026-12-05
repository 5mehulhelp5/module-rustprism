<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Image;

use Magento\Framework\Image;
use Magento\Framework\Image\Factory as ImageFactory;
use Storeframe\Rustprism\Model\Batch;

/**
 * The image object the resize service gets while the rustprism program may draw.
 *
 * It decodes and draws nothing. The rules, the watermark settings and the resize are kept in the
 * order they came, and a save() to a full path hands the job to Model/Batch. Whatever the program
 * does not draw is handed to a real image from the framework's factory instead, with the kept calls
 * replayed on it first: a watermark, a save without exactly one resize to a whole width and height,
 * a rule changed after the resize, and every other drawing call. From then on this object only
 * passes calls on to that real image.
 */
class RecordingImage extends Image
{
    /** Calls the GD adapter reads at resize time; one of them after the resize changes nothing there. */
    private const RULES = ['keepAspectRatio', 'keepFrame', 'keepTransparency', 'constrainOnly', 'backgroundColor'];

    /**
     * @var array<int, array{0:string, 1:array}>
     */
    private array $calls = [];

    /**
     * @var Image|null
     */
    private ?Image $real = null;

    /**
     * @var int
     */
    private int $resizes = 0;

    /**
     * @var bool
     */
    private bool $drawable = true;

    /**
     * @var int|null
     */
    private ?int $width = null;

    /**
     * @var int|null
     */
    private ?int $height = null;

    /**
     * The parent constructor is not called on purpose: it would ask the adapter to decode the file.
     *
     * @param Adapter $adapter opened on $fileName
     * @param Batch $batch
     * @param ImageFactory $imageFactory the framework's factory, for the real image
     * @param string $fileName
     */
    public function __construct(
        Adapter $adapter,
        private readonly Batch $batch,
        private readonly ImageFactory $imageFactory,
        string $fileName
    ) {
        $this->_adapter = $adapter;
        $this->_fileName = $fileName;
    }

    /**
     * Keeps a call and applies it to the adapter, or passes it to the real image once there is one.
     *
     * @param string $method
     * @param array $arguments
     * @return mixed
     */
    private function keep(string $method, array $arguments)
    {
        if ($this->real !== null) {
            return $this->real->$method(...$arguments);
        }
        if ($this->resizes > 0 && in_array($method, self::RULES, true)) {
            $this->drawable = false;
        }
        $this->calls[] = [$method, $arguments];
        return $this->_adapter->$method(...$arguments);
    }

    /**
     * The real image, built on first use with every kept call replayed in order.
     *
     * @return Image
     */
    private function real(): Image
    {
        if ($this->real === null) {
            $real = $this->imageFactory->create($this->_fileName);
            foreach ($this->calls as [$method, $arguments]) {
                $real->$method(...$arguments);
            }
            $this->real = $real;
            $this->calls = [];
        }
        return $this->real;
    }

    /**
     * A positive whole number given as an integer or as digits; null for anything else.
     *
     * @param mixed $value
     * @return int|null
     */
    private function wholeNumber($value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * @inheritdoc
     */
    public function keepAspectRatio($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function keepFrame($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function keepTransparency($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function constrainOnly($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function backgroundColor($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function quality($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function resize($width, $height = null)
    {
        $arguments = func_get_args();
        if ($this->real === null) {
            $this->resizes++;
            $this->width = $this->wholeNumber($width);
            $this->height = $this->wholeNumber($height);
        }
        $this->keep(__FUNCTION__, $arguments);
    }

    /**
     * @inheritdoc
     */
    public function setWatermarkPosition($position)
    {
        $this->keep(__FUNCTION__, func_get_args());
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setWatermarkImageOpacity($imageOpacity)
    {
        $this->keep(__FUNCTION__, func_get_args());
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setWatermarkWidth($width)
    {
        $this->keep(__FUNCTION__, func_get_args());
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setWatermarkHeight($height)
    {
        $this->keep(__FUNCTION__, func_get_args());
        return $this;
    }

    /**
     * Hands the job to the batch when the program can draw it; otherwise the real image saves.
     *
     * @param null|string $destination
     * @param null|string $newFileName
     * @return void
     */
    public function save($destination = null, $newFileName = null)
    {
        $arguments = func_get_args();
        $plain = $this->real === null && $this->drawable && $this->resizes === 1
            && $this->width !== null && $this->height !== null
            && is_string($destination) && $destination !== '' && $newFileName === null;
        if (!$plain) {
            $this->real()->save(...$arguments);
            return;
        }
        $this->batch->add($this->_fileName, $destination, $this->width, $this->height, $this->_adapter, $this->calls);
    }

    /**
     * @inheritdoc
     */
    public function watermark(
        $watermarkImage,
        $positionX = 0,
        $positionY = 0,
        $watermarkImageOpacity = 30,
        $repeat = false
    ) {
        $this->real()->watermark(...func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function open()
    {
        $this->real()->open();
    }

    /**
     * @inheritdoc
     */
    public function display()
    {
        $this->real()->display();
    }

    /**
     * @inheritdoc
     */
    public function rotate($angle)
    {
        $this->real()->rotate(...func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function crop($top = 0, $left = 0, $right = 0, $bottom = 0)
    {
        $this->real()->crop(...func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function setImageBackgroundColor($color)
    {
        $this->real()->setImageBackgroundColor(...func_get_args());
    }

    /**
     * @inheritdoc
     */
    public function createPngFromString($text, $font = '')
    {
        $this->real()->createPngFromString(...func_get_args());
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getMimeType()
    {
        return $this->real !== null ? $this->real->getMimeType() : parent::getMimeType();
    }

    /**
     * @inheritdoc
     */
    public function getImageType()
    {
        return $this->real !== null ? $this->real->getImageType() : parent::getImageType();
    }

    /**
     * @inheritdoc
     */
    public function getOriginalWidth()
    {
        return $this->real !== null ? $this->real->getOriginalWidth() : parent::getOriginalWidth();
    }

    /**
     * @inheritdoc
     */
    public function getOriginalHeight()
    {
        return $this->real !== null ? $this->real->getOriginalHeight() : parent::getOriginalHeight();
    }
}
