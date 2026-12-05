<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\Image;

/**
 * Stands in for the framework's drawing image: it keeps every call in order and, on save, writes a
 * file.
 */
class CoreImage extends Image
{
    /**
     * @var array<int, array{0:string, 1:array}>
     */
    public array $calls = [];

    /**
     * @param string|null $fileName
     * @param SaveLog|null $log shared across images
     */
    public function __construct(
        public readonly ?string $fileName = null,
        private readonly ?SaveLog $log = null
    ) {
    }

    /**
     * Keeps the call; save writes the file.
     *
     * @param string $method
     * @param array $arguments
     * @return mixed
     */
    private function keep(string $method, array $arguments)
    {
        $this->calls[] = [$method, $arguments];
        if ($method === 'save') {
            $file = isset($arguments[1]) ? $arguments[0] . '/' . $arguments[1] : $arguments[0];
            if ($this->log !== null) {
                $this->log->lines[] = 'save ' . $file;
            }
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, 'drawn by the framework');
        }
        return str_starts_with($method, 'setWatermark') ? $this : null;
    }

    /**
     * The names of the calls made, in order.
     *
     * @return string[]
     */
    public function methods(): array
    {
        return array_column($this->calls, 0);
    }

    // phpcs:disable Magento2.Commenting.ClassAndInterfacePHPDocFormatting, Squiz.Commenting.FunctionComment
    public function open()
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function save($destination = null, $newFileName = null)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function rotate($angle)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function resize($width, $height = null)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function keepAspectRatio($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function keepFrame($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function keepTransparency($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function constrainOnly($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function backgroundColor($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function quality($value)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function watermark(
        $watermarkImage,
        $positionX = 0,
        $positionY = 0,
        $watermarkImageOpacity = 30,
        $repeat = false
    ) {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function setWatermarkPosition($position)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function setWatermarkImageOpacity($imageOpacity)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function setWatermarkWidth($width)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function setWatermarkHeight($height)
    {
        return $this->keep(__FUNCTION__, func_get_args());
    }

    public function getMimeType()
    {
        $this->keep(__FUNCTION__, func_get_args());
        return 'image/from-the-framework';
    }
    // phpcs:enable
}
