<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Conditions;
use Storeframe\Rustprism\Model\Copy\LastConversion;
use Storeframe\Rustprism\Model\Copy\Report;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Cores;
use Storeframe\Rustprism\Model\PageCacheEmptied;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryFlags;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryWorkList;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * The copies in words.
 */
class ReportTest extends TestCase
{
    /**
     * @var MemoryWorkList
     */
    private MemoryWorkList $table;

    /**
     * @var MemoryFlags
     */
    private MemoryFlags $flags;

    protected function setUp(): void
    {
        $this->table = new MemoryWorkList();
        $this->flags = new MemoryFlags();
    }

    /**
     * @param array<string, mixed> $settings
     * @param string|null $binaryProblem
     * @param array<string, mixed>|null $last the last run
     * @return Report
     */
    private function report(array $settings = [], ?string $binaryProblem = null, ?array $last = null): Report
    {
        $settings = Shop::settings($settings);
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('binaryProblem')->willReturn($binaryProblem);
        $cores = $this->createStub(Cores::class);
        $cores->method('count')->willReturn(8);
        $cores->method('half')->willReturn(4);
        $lastConversion = $this->createStub(LastConversion::class);
        $lastConversion->method('read')->willReturn($last);
        return new Report(
            $settings,
            new Conditions($settings, $readiness),
            $cores,
            $this->table,
            $lastConversion,
            new PageCacheEmptied($this->flags, new FixedClock())
        );
    }

    public function testEverythingOff(): void
    {
        $report = $this->report([Settings::XML_PATH_ENABLED => '0', Settings::XML_PATH_OUTPUT_ENABLED => '0',
            Settings::XML_PATH_OUTPUT_QUEUE => '0']);

        $this->assertSame([
            'compression:   off (rustprism/compression/enabled), formats: webp, quality: webp 80, threads: 4 (half of 8 cores)',
            'conversion:    OFF: no copies are made',
            'page output:   off (rustprism/output/enabled, as set for the default store), pictures seen in pages are added: no',
            'work list:     empty',
            'last convert:  none recorded',
            'page cache:    no emptying seen yet: copies whose original changed or is gone stay on disk until one is',
        ], $report->lines());
        $this->assertFalse($report->failing());
        $this->assertFalse($report->enabled());
    }

    public function testSwitchedOnAndReady(): void
    {
        $report = $this->report([Settings::XML_PATH_FORMATS => 'webp,avif', Settings::XML_PATH_THREADS => '3']);
        $lines = $report->lines();

        $this->assertSame(
            'compression:   on (rustprism/compression/enabled), formats: avif, webp, quality: avif 65, webp 80, threads: 3',
            $lines[0]
        );
        $this->assertSame('conversion:    READY: a background job makes copies every five minutes', $lines[1]);
        $this->assertSame(
            'page output:   on (rustprism/output/enabled, as set for the default store), pictures seen in pages are added: yes',
            $lines[2]
        );
        $this->assertFalse($report->failing());
        $this->assertTrue($report->enabled());
    }

    public function testSwitchedOnAndNotReadySaysWhy(): void
    {
        $report = $this->report([], 'binary missing: /module/bin/rustprism-x86_64');

        $this->assertSame('conversion:    NOT READY: binary missing: /module/bin/rustprism-x86_64', $report->lines()[1]);
        $this->assertTrue($report->failing());

        $none = $this->report([Settings::XML_PATH_FORMATS => '']);
        $this->assertStringContainsString('formats: none, threads', $none->lines()[0]);
        $this->assertSame('conversion:    NOT READY: no format is chosen', $none->lines()[1]);
    }

    public function testTheWorkListIsCountedPerFormatAndStateWithWhatFinishedCopiesSave(): void
    {
        $this->table->seed('a.jpg', 'webp', ['state' => 'done', 'bytes_in' => 3_000_000, 'bytes_out' => 1_200_000]);
        $this->table->seed('b.jpg', 'webp', ['state' => 'done', 'bytes_in' => 1_000_000, 'bytes_out' => 300_000]);
        $this->table->seed('c.jpg', 'webp', ['state' => 'skipped', 'bytes_in' => 500_000, 'bytes_out' => 490_000]);
        $this->table->seed('d.jpg', 'webp');
        $this->table->seed('e.jpg', 'webp', ['state' => 'failed']);
        $this->table->seed('f.jpg', 'webp', ['state' => 'gone']);
        $this->table->seed('a.jpg', 'avif', ['state' => 'done', 'bytes_in' => 3_000_000, 'bytes_out' => 900_000]);

        $lines = $this->report()->lines();

        $this->assertSame(
            'work list:     avif: 0 new, 1 done, 0 skipped, 0 failed, 0 gone; 3.0 MB of originals as 0.9 MB of copies, 2.1 MB saved',
            $lines[3]
        );
        $this->assertSame(
            '               webp: 1 new, 2 done, 1 skipped, 1 failed, 1 gone; 4.0 MB of originals as 1.5 MB of copies, 2.5 MB saved',
            $lines[4]
        );
    }

    public function testATableThatCannotBeReadIsSaidNotThrown(): void
    {
        $this->table->failure = new \RuntimeException('table missing');

        $this->assertSame('work list:     unavailable: table missing', $this->report()->lines()[3]);
    }

    public function testTheLastRunAndTheLastEmptyingAreShown(): void
    {
        $this->flags->flags['storeframe_rustprism_page_cache_emptied'] = 1_900_000_000;
        $report = $this->report([], null, ['time' => '2030-01-02T03:04:05+00:00', 'status' => 'ok', 'done' => 40,
            'skipped' => 3, 'failed' => 1, 'missing' => 1, 'gone' => 1, 'changed' => 2, 'removed' => 5,
            'bytes_in' => 12_340_000, 'bytes_out' => 4_560_000, 'seconds' => 12.345, 'left' => true]);
        $lines = $report->lines();

        $this->assertSame(
            'last convert:  2030-01-02T03:04:05+00:00: 40 converted (12.3 MB of originals as 4.6 MB of copies), 3 skipped, '
            . '1 failed, 2 without an original, 2 changed originals queued again, 5 old copies removed, 12.35 s in the program'
            . '; the time was used up with pictures still waiting',
            $lines[4]
        );
        $this->assertSame('page cache:    last emptied 2030-03-17T17:46:40+00:00', $lines[5]);
    }

    public function testARunThatDidNothingOrWasStoppedSaysSo(): void
    {
        $report = $this->report();

        $this->assertSame('nothing done: another run is at work', $report->summary(['status' => 'locked', 'reason' => 'another run is at work']));
        $this->assertSame('nothing done: no format is chosen', $report->summary(['status' => 'not_ready', 'reason' => 'no format is chosen']));
        $this->assertStringEndsWith(
            '0.00 s in the program; stopped: the program refused the job list: usage',
            $report->summary(['status' => 'stopped', 'reason' => 'the program refused the job list: usage'])
        );
    }
}
