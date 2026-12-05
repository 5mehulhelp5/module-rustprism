<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\Image\Factory;
use Magento\MediaStorage\Service\ImageResize;

/**
 * Calls the image factory and the image the way the media storage resize service does: the same calls
 * in the same order as its makeImage() and generateResizedImage(), a target skipped when its file is
 * there, one yield per original with the count as value and the error text in the key.
 *
 * It extends the service only so that the plugin under test gets the type it declares.
 */
class CoreLikeResize extends ImageResize
{
    /**
     * @param Factory $imageFactory
     * @param Sandbox $sandbox
     * @param array<string, array<string, mixed>> $viewImages image parameters by cache folder name
     */
    public function __construct(
        private readonly Factory $imageFactory,
        private readonly Sandbox $sandbox,
        private readonly array $viewImages
    ) {
    }

    /**
     * Image parameters as the catalog's parameter builder gives them.
     *
     * @param int|null $width
     * @param int|null $height
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    public static function params(?int $width, ?int $height, array $more = []): array
    {
        return $more + [
            'image_width' => $width,
            'image_height' => $height,
            'keep_aspect_ratio' => true,
            'keep_frame' => true,
            'keep_transparency' => true,
            'constrain_only' => true,
            'background' => [255, 255, 255],
            'quality' => 80,
        ];
    }

    /**
     * @inheritdoc
     */
    public function resizeFromImageName(string $originalImageName, bool $skipHiddenImages = false)
    {
        foreach ($this->viewImages as $folder => $viewImage) {
            $this->resizeOne($viewImage, $folder, $originalImageName);
        }
    }

    /**
     * As the service's generator, over the given originals instead of the product gallery.
     *
     * @param array|null $themes the original file names
     * @param bool $skipHiddenImages
     * @return \Generator
     */
    public function resizeFromThemes(?array $themes = null, bool $skipHiddenImages = false): \Generator
    {
        $count = count((array) $themes);
        foreach ((array) $themes as $originalImageName) {
            $error = '';
            try {
                foreach ($this->viewImages as $folder => $viewImage) {
                    $this->resizeOne($viewImage, $folder, $originalImageName);
                }
            } catch (\Exception $e) {
                $error = $e->getMessage();
            }
            yield ['filename' => $originalImageName, 'error' => (string) $error] => $count;
        }
    }

    /**
     * @param array<string, mixed> $imageParams
     * @param string $folder
     * @param string $originalImageName
     * @return void
     */
    private function resizeOne(array $imageParams, string $folder, string $originalImageName): void
    {
        $originalImagePath = $this->sandbox->root . '/media/catalog/product/' . $originalImageName;
        $imageAssetPath = $this->sandbox->target($folder, $originalImageName);
        if (is_file($imageAssetPath)) {
            return;
        }
        $image = $this->imageFactory->create($originalImagePath);
        $image->keepAspectRatio($imageParams['keep_aspect_ratio']);
        $image->keepFrame($imageParams['keep_frame']);
        $image->keepTransparency($imageParams['keep_transparency']);
        $image->constrainOnly($imageParams['constrain_only']);
        $image->backgroundColor($imageParams['background']);
        $image->quality($imageParams['quality']);

        if ($imageParams['image_width'] !== null && $imageParams['image_height'] !== null) {
            $image->resize($imageParams['image_width'], $imageParams['image_height']);
        }

        if (isset($imageParams['watermark_file'])) {
            if ($imageParams['watermark_height'] !== null) {
                $image->setWatermarkHeight($imageParams['watermark_height']);
            }
            if ($imageParams['watermark_width'] !== null) {
                $image->setWatermarkWidth($imageParams['watermark_width']);
            }
            if ($imageParams['watermark_position'] !== null) {
                $image->setWatermarkPosition($imageParams['watermark_position']);
            }
            if ($imageParams['watermark_image_opacity'] !== null) {
                $image->setWatermarkImageOpacity($imageParams['watermark_image_opacity']);
            }
            $image->watermark($this->sandbox->root . '/media/watermark/' . $imageParams['watermark_file']);
        }

        $image->save($imageAssetPath);
    }
}
