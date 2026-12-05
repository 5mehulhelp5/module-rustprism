<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Image;

use Magento\Framework\Image\AdapterFactory;
use Magento\Framework\Image\Factory as ImageFactory;
use Magento\Framework\ObjectManagerInterface;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Readiness;

/**
 * The image factory the resize service gets (etc/di.xml); no other class does.
 *
 * It hands out the recording image when a batch is open, the program may draw (Model/Readiness) and
 * the file is a JPEG or a PNG by its content. In every other case, and for every other way of calling
 * it, it is the framework's factory.
 *
 * The object manager builds the adapter and the recording image, as the framework's factory builds
 * its own two, so that plugins declared on the image adapter apply to the module's adapter too.
 */
class Factory extends ImageFactory
{
    /**
     * @param ObjectManagerInterface $objectManager
     * @param AdapterFactory $adapterFactory
     * @param Readiness $readiness
     * @param Batch $batch
     */
    public function __construct(
        ObjectManagerInterface $objectManager,
        AdapterFactory $adapterFactory,
        private readonly Readiness $readiness,
        private readonly Batch $batch
    ) {
        parent::__construct($objectManager, $adapterFactory);
    }

    /**
     * The recording image for a picture the program can draw; otherwise the framework's image.
     *
     * @param string|null $fileName
     * @param string|null $adapterName
     * @return \Magento\Framework\Image
     */
    public function create($fileName = null, $adapterName = null)
    {
        if (!is_string($fileName) || $fileName === '' || !empty($adapterName)
            || !$this->batch->accepts() || !$this->readiness->ready()
        ) {
            return parent::create($fileName, $adapterName);
        }
        try {
            $adapter = $this->objectManager->create(Adapter::class);
            $adapter->open($fileName);
            $type = $adapter->getImageType();
        } catch (\Exception $e) {
            // a file that cannot be looked at: the framework's image reports it in its own words
            return parent::create($fileName, $adapterName);
        }
        if ($type !== IMAGETYPE_JPEG && $type !== IMAGETYPE_PNG) {
            return parent::create($fileName, $adapterName);
        }
        return $this->objectManager->create(RecordingImage::class, ['adapter' => $adapter, 'fileName' => $fileName]);
    }
}
