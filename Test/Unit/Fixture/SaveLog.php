<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

/**
 * "save <file>" for every file a stand-in framework image saved, in order, shared by those images.
 */
class SaveLog
{
    /**
     * @var string[]
     */
    public array $lines = [];
}
