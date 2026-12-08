<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use Magento\Framework\Image\Adapter\Gd2;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\SourceLimit;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * The pixel cap handed to the program, against the framework's own decision to refuse a file.
 */
class SourceLimitTest extends TestCase
{
    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    /**
     * The bytes the framework's GD adapter says a PNG of this size needs, asked from its own code.
     *
     * @param int $width
     * @param int $height
     * @return int
     */
    private function frameworkNeeds(int $width, int $height): int
    {
        $file = $this->sandbox->root . '/claimed.png';
        file_put_contents(
            $file,
            "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR" . pack('NN', $width, $height) . "\x08\x06\x00\x00\x00"
        );
        $adapter = (new \ReflectionClass(Gd2::class))->newInstanceWithoutConstructor();
        $need = new \ReflectionMethod(Gd2::class, '_getImageNeedMemorySize');
        $need->setAccessible(true);
        return (int) $need->invoke($adapter, $file);
    }

    public function testNoMemoryLimitMeansNoCap(): void
    {
        $this->assertNull((new SourceLimit('-1', 50_000_000))->pixels());
    }

    public function testThePictureAtTheCapIsOneTheFrameworkOpensAndOnePixelMoreIsRefusedByIt(): void
    {
        $cases = [
            ['756M', 756 * 1024 * 1024, 120 * 1024 * 1024],
            ['2G', 2 * 1024 * 1024 * 1024, 300 * 1024 * 1024],
            ['128m', 128 * 1024 * 1024, 2 * 1024 * 1024],
            ['900000K', 900000 * 1024, 31 * 1024 * 1024 + 4096],
            ['268435456', 268435456, 10_000_001],
        ];
        foreach ($cases as [$memoryLimit, $bytes, $used]) {
            $cap = (new SourceLimit($memoryLimit, $used))->pixels();

            $this->assertIsInt($cap, $memoryLimit);
            $this->assertGreaterThan(0, $cap, $memoryLimit);
            $this->assertLessThanOrEqual($bytes, $used + $this->frameworkNeeds($cap, 1), $memoryLimit);
            $this->assertGreaterThan($bytes, $used + $this->frameworkNeeds($cap + 1, 1), $memoryLimit);
        }
    }

    public function testALimitAlreadyUsedUpAllowsNoPixel(): void
    {
        $this->assertSame(0, (new SourceLimit('64M', 64 * 1024 * 1024))->pixels());
        $this->assertSame(0, (new SourceLimit('64M', 80 * 1024 * 1024))->pixels());
        $this->assertSame(0, (new SourceLimit('0', 1))->pixels());
    }

    public function testItReadsThisProcessWhenNothingIsGiven(): void
    {
        $limit = (string) ini_get('memory_limit');
        $cap = (new SourceLimit())->pixels();

        $limit === '-1' ? $this->assertNull($cap) : $this->assertIsInt($cap);
    }
}
