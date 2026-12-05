<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Console;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Console\Command\Status;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Report;
use Storeframe\Rustprism\Model\LastRun;
use Storeframe\Rustprism\Model\Readiness;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What `rustprism:status` prints and its exit code.
 */
class StatusTest extends TestCase
{
    /**
     * @param array<string, mixed> $state enabled, threads, binary, storage, adapter, hook, version, lastRun
     * @return CommandTester
     */
    private function show(array $state): CommandTester
    {
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('enabled')->willReturn($state['enabled'] ?? true);
        $readiness->method('threads')->willReturn($state['threads'] ?? 0);
        $readiness->method('binaryProblem')->willReturn($state['binary'] ?? null);
        $readiness->method('storageProblem')->willReturn($state['storage'] ?? null);
        $readiness->method('adapterProblem')->willReturn($state['adapter'] ?? null);
        $readiness->method('imageHookProblem')->willReturn($state['hook'] ?? null);
        $binary = $this->createStub(Binary::class);
        $binary->method('path')->willReturn('/module/bin/rustprism-x86_64');
        $binary->method('version')->willReturn($state['version'] ?? null);
        $lastRun = $this->createStub(LastRun::class);
        $lastRun->method('read')->willReturn($state['lastRun'] ?? null);
        $tester = new CommandTester(new Status($readiness, $binary, $lastRun, $this->createStub(Report::class)));
        $tester->execute([]);
        return $tester;
    }

    public function testTheCommandIsNamed(): void
    {
        $command = new Status(
            $this->createStub(Readiness::class),
            $this->createStub(Binary::class),
            $this->createStub(LastRun::class),
            $this->createStub(Report::class)
        );

        $this->assertSame('rustprism:status', $command->getName());
    }

    public function testAMissingBinaryIsShownAndIsAProblemWhileSwitchedOn(): void
    {
        $tester = $this->show(['binary' => 'binary missing: /module/bin/rustprism-x86_64']);
        $output = $tester->getDisplay();

        $this->assertStringContainsString('binary:        /module/bin/rustprism-x86_64', $output);
        $this->assertStringContainsString('version:       unavailable (accepted: rustprism 0.1.0)', $output);
        $this->assertStringContainsString('binary check:  binary missing: /module/bin/rustprism-x86_64', $output);
        $this->assertStringContainsString('setting:       on (rustprism/resize/enabled), threads: all cores', $output);
        $this->assertStringContainsString('storage:       ok', $output);
        $this->assertStringContainsString('image adapter: ok', $output);
        $this->assertStringContainsString('image object:  ok', $output);
        $this->assertStringContainsString('result:        NOT ACTIVE', $output);
        $this->assertStringContainsString('last run:      none recorded', $output);
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testAVersionThatCannotBeAskedDoesNotStopTheCommand(): void
    {
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('enabled')->willReturn(true);
        $readiness->method('binaryProblem')->willReturn('PHP cannot start a program: proc_open is disabled');
        $binary = $this->createStub(Binary::class);
        $binary->method('path')->willReturn('/module/bin/rustprism-x86_64');
        $binary->method('version')->willThrowException(new \Error('Call to undefined function proc_open()'));
        $tester = new CommandTester(new Status($readiness, $binary, $this->createStub(LastRun::class), $this->createStub(Report::class)));

        $tester->execute([]);

        $this->assertStringContainsString('version:       unavailable', $tester->getDisplay());
        $this->assertStringContainsString(
            'binary check:  PHP cannot start a program: proc_open is disabled',
            $tester->getDisplay()
        );
        $this->assertStringContainsString('result:        NOT ACTIVE', $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testSwitchedOffIsNotAProblem(): void
    {
        $tester = $this->show(['enabled' => false, 'binary' => 'binary missing: /module/bin/rustprism-x86_64']);

        $this->assertStringContainsString('setting:       off (rustprism/resize/enabled)', $tester->getDisplay());
        $this->assertStringContainsString('result:        OFF', $tester->getDisplay());
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testEverythingInOrderIsActiveWithTheLastRun(): void
    {
        $tester = $this->show([
            'version' => 'rustprism 0.1.0',
            'threads' => 4,
            'lastRun' => ['time' => '2030-01-02T03:04:05+00:00', 'asked' => 960, 'drawn' => 950, 'refused' => 4,
                'failed' => 5, 'missing' => 1, 'by_core' => 10, 'errors' => 2, 'seconds' => 1.4321],
        ]);
        $output = $tester->getDisplay();

        $this->assertStringContainsString('version:       rustprism 0.1.0 (accepted: rustprism 0.1.0)', $output);
        $this->assertStringContainsString('binary check:  ok', $output);
        $this->assertStringContainsString('threads: 4', $output);
        $this->assertStringContainsString('result:        ACTIVE', $output);
        $this->assertStringContainsString(
            'last run:      2030-01-02T03:04:05+00:00: 960 pictures asked, 950 drawn by the program, '
            . '10 handed to the framework (4 refused, 5 failed, 1 missing), 2 originals with an error, '
            . '1.43 s in the program',
            $output
        );
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testAHookOnTheImageObjectIsTheReasonTheFrameworkDraws(): void
    {
        $tester = $this->show([
            'version' => 'rustprism 0.1.0',
            'hook' => 'another module hooks the image object: core draws',
        ]);

        $this->assertStringContainsString(
            'image object:  another module hooks the image object: core draws',
            $tester->getDisplay()
        );
        $this->assertStringContainsString('result:        NOT ACTIVE', $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testAStorageOrAdapterProblemIsNotActive(): void
    {
        $storage = $this->show(['storage' => 'media files are kept in the database']);
        $this->assertStringContainsString(
            'storage:       media files are kept in the database',
            $storage->getDisplay()
        );
        $this->assertStringContainsString('result:        NOT ACTIVE', $storage->getDisplay());
        $this->assertSame(1, $storage->getStatusCode());

        $adapter = $this->show(['adapter' => 'the configured image adapter is "IMAGEMAGICK", not GD2']);
        $this->assertStringContainsString('image adapter: the configured image adapter is', $adapter->getDisplay());
        $this->assertSame(1, $adapter->getStatusCode());
    }

    public function testTheCopiesAreReportedAfterTheResizeLines(): void
    {
        $report = $this->createStub(Report::class);
        $report->method('lines')->willReturn(['compression:   off', 'conversion:    OFF: no copies are made']);
        $tester = new CommandTester(new Status(
            $this->createStub(Readiness::class),
            $this->createStub(Binary::class),
            $this->createStub(LastRun::class),
            $report
        ));

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringEndsWith(
            "last run:      none recorded\ncompression:   off\nconversion:    OFF: no copies are made\n",
            $tester->getDisplay()
        );
    }

    public function testCopiesThatAreSwitchedOnAndCannotBeMadeAreAProblem(): void
    {
        $report = $this->createStub(Report::class);
        $report->method('lines')->willReturn(['conversion:    NOT READY: no format is chosen']);
        $report->method('failing')->willReturn(true);
        $tester = new CommandTester(new Status(
            $this->createStub(Readiness::class),
            $this->createStub(Binary::class),
            $this->createStub(LastRun::class),
            $report
        ));

        $this->assertSame(1, $tester->execute([]));
    }

    public function testAReportThatFailsDoesNotTakeTheStatusWithIt(): void
    {
        $report = $this->createStub(Report::class);
        $report->method('lines')->willThrowException(new \RuntimeException('no table'));
        $tester = new CommandTester(new Status(
            $this->createStub(Readiness::class),
            $this->createStub(Binary::class),
            $this->createStub(LastRun::class),
            $report
        ));

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('compression:   unavailable: no table', $tester->getDisplay());
    }
}
