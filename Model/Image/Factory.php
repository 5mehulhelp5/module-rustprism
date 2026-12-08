<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Image;

use Magento\Framework\Image\AdapterFactory;
use Magento\Framework\Image\Factory as ImageFactory;
use Magento\Framework\ObjectManagerInterface;
use Storeframe\Rustprism\Model\Batch;

/**
 * The image factory the resize service gets (etc/di.xml); no other class does.
 *
 * It hands out the recording image when a batch is open, the program may draw (Gate) and the file is
 * a JPEG or a PNG by its content. In every other case, and for every other way of calling it, it is
 * the framework's factory. A batch is open only while the setting is on (Plugin/FlushBatch), so with
 * the setting off a call costs one comparison before the framework's factory answers.
 *
 * The object manager builds the adapter and the recording image, as the framework's factory builds
 * its own two, so that plugins declared on the image adapter apply to the module's adapter too.
 */
class Factory extends ImageFactory
{
    /**
     * @param ObjectManagerInterface $objectManager
     * @param AdapterFactory $adapterFactory
     * @param Gate $gate
     * @param Batch $batch
     */
    public function __construct(
        ObjectManagerInterface $objectManager,
        AdapterFactory $adapterFactory,
        private readonly Gate $gate,
        private readonly Batch $batch
    ) {
        parent::__construct($objectManager, $adapterFactory);
    }

    /**
     * The recording image for a picture the program can draw; otherwise the framework's image.
     *
     * Nothing of the module's own checks can fail the call: whatever they throw, the framework's
     * factory answers, with its own errors.
     *
     * @param string|null $fileName
     * @param string|null $adapterName
     * @return \Magento\Framework\Image
     */
    public function create($fileName = null, $adapterName = null)
    {
        if (is_string($fileName) && $fileName !== '' && empty($adapterName)) {
            try {
                $recording = $this->recording($fileName);
            } catch (\Throwable $e) {
                $recording = null;
            }
            if ($recording !== null) {
                return $recording;
            }
        }
        return parent::create($fileName, $adapterName);
    }

    /**
     * The recording image when a batch is open, the program may draw and the file is a JPEG or a PNG.
     *
     * A file that cannot be looked at throws here; the framework's image then reports it in its own
     * words.
     *
     * @param string $fileName
     * @return RecordingImage|null
     */
    private function recording(string $fileName): ?RecordingImage
    {
        if (!$this->batch->accepts() || !$this->gate->ready()) {
            return null;
        }
        $adapter = $this->objectManager->create(Adapter::class);
        $adapter->open($fileName);
        $type = $adapter->getImageType();
        if ($type !== IMAGETYPE_JPEG && $type !== IMAGETYPE_PNG) {
            return null;
        }
        return $this->objectManager->create(
            RecordingImage::class,
            ['adapter' => $adapter, 'fileName' => $fileName]
        );
    }
}
