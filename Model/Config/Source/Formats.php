<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The formats a copy can have, for the setting.
 */
class Formats implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'avif', 'label' => __('AVIF')],
            ['value' => 'webp', 'label' => __('WebP')],
        ];
    }
}
