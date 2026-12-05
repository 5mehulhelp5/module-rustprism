<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\Image\Factory;

/**
 * Stands in for the framework's image factory: hands out CoreImage objects and keeps them.
 */
class CoreFactory extends Factory
{
    /**
     * @var CoreImage[]
     */
    public array $images = [];

    /**
     * @var SaveLog
     */
    public SaveLog $log;

    /**
     * @var array<string, \Exception> by a part of the target path: save of that target throws
     */
    public array $saveErrors = [];

    /**
     * @var array<string, \Exception> by original path: creating its image throws, as for a corrupt file
     */
    public array $openErrors = [];

    public function __construct()
    {
        $this->log = new SaveLog();
    }

    /**
     * @inheritdoc
     */
    public function create($fileName = null, $adapterName = null)
    {
        if (isset($this->openErrors[$fileName])) {
            throw $this->openErrors[$fileName];
        }
        $image = new class ($fileName, $this) extends CoreImage {
            /**
             * @param string|null $fileName
             * @param CoreFactory $factory
             */
            public function __construct(?string $fileName, private readonly CoreFactory $factory)
            {
                parent::__construct($fileName, $factory->log);
            }

            /**
             * @inheritdoc
             */
            public function save($destination = null, $newFileName = null)
            {
                $arguments = func_get_args();
                foreach ($this->factory->saveErrors as $part => $error) {
                    if (str_contains((string) $destination, $part)) {
                        $this->calls[] = ['save', $arguments];
                        throw $error;
                    }
                }
                return parent::save(...$arguments);
            }
        };
        $this->images[] = $image;
        return $image;
    }
}
