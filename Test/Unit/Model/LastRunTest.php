<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;
use Magento\Framework\Phrase;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\LastRun;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * The counts of the last process that handed pictures to the program.
 */
class LastRunTest extends TestCase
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

    public function testNothingIsKnownBeforeAFirstRun(): void
    {
        $this->assertNull((new LastRun($this->sandbox->filesystem()))->read());
    }

    public function testCountsOfOneProcessAddUpAndAnotherProcessReadsThem(): void
    {
        $lastRun = new LastRun($this->sandbox->filesystem());
        $lastRun->add(['asked' => 10, 'drawn' => 8, 'refused' => 1, 'failed' => 1, 'missing' => 0, 'by_core' => 2,
            'errors' => 0, 'seconds' => 0.25]);
        $lastRun->add(['asked' => 5, 'drawn' => 5, 'refused' => 0, 'failed' => 0, 'missing' => 0, 'by_core' => 0,
            'errors' => 1, 'seconds' => 0.5]);

        $read = (new LastRun($this->sandbox->filesystem()))->read();

        $this->assertSame(15, $read['asked']);
        $this->assertSame(13, $read['drawn']);
        $this->assertSame(1, $read['refused']);
        $this->assertSame(1, $read['failed']);
        $this->assertSame(2, $read['by_core']);
        $this->assertSame(1, $read['errors']);
        $this->assertSame(0.75, $read['seconds']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $read['time']);
        $this->assertFileExists($this->sandbox->root . '/var/rustprism/last_run.json');
    }

    public function testANewProcessStartsItsOwnCounts(): void
    {
        (new LastRun($this->sandbox->filesystem()))->add(['asked' => 10, 'drawn' => 10]);
        $second = new LastRun($this->sandbox->filesystem());
        $second->add(['asked' => 2, 'drawn' => 1]);

        $this->assertSame(2, $second->read()['asked']);
        $this->assertSame(1, $second->read()['drawn']);
    }

    public function testAFileThatCannotBeWrittenOrReadNeverThrows(): void
    {
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willThrowException(new FileSystemException(new Phrase('no')));
        $lastRun = new LastRun($filesystem);

        $lastRun->add(['asked' => 1]);

        $this->assertNull($lastRun->read());
    }

    public function testABrokenFileReadsAsNothing(): void
    {
        mkdir($this->sandbox->root . '/var/rustprism', 0777, true);
        file_put_contents($this->sandbox->root . '/var/rustprism/last_run.json', '{"asked": 1');

        $this->assertNull((new LastRun($this->sandbox->filesystem()))->read());
    }
}
