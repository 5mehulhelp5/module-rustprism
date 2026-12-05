<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The formats copies can have, for the setting: one of them, or both.
 */
class Formats implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'webp', 'label' => __('WebP')],
            ['value' => 'avif', 'label' => __('AVIF')],
            ['value' => 'avif,webp', 'label' => __('AVIF and WebP')],
        ];
    }
}
