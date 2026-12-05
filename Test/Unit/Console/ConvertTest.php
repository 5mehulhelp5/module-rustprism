<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Console;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Console\Command\Convert;
use Storeframe\Rustprism\Model\Copy\Discovery;
use Storeframe\Rustprism\Model\Copy\Report;
use Storeframe\Rustprism\Model\Copy\Run;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What `rustprism:convert` asks of the classes behind it, what it prints and its exit code.
 */
class ConvertTest extends TestCase
{
    /**
     * @var list<array> the searches that were asked for
     */
    private array $searches = [];

    /**
     * @var list<array> the runs that were asked for, without their progress callback
     */
    private array $runs = [];

    /**
     * @param array<string, mixed> $state enabled, failing, found, result
     * @return CommandTester
     */
    private function command(array $state = []): CommandTester
    {
        $discovery = $this->createStub(Discovery::class);
        $discovery->method('add')->willReturnCallback(function (...$arguments) use ($state): array {
            $this->searches[] = $arguments;
            return $state['found'] ?? ['found' => 12, 'added' => 10, 'full' => false];
        });
        $run = $this->createStub(Run::class);
        $run->method('execute')->willReturnCallback(function (float $budget, ?array $formats, callable $progress) use ($state): array {
            $this->runs[] = [$budget, $formats];
            $progress(['done' => 8, 'skipped' => 1, 'failed' => 0]);
            return $state['result'] ?? ['status' => 'ok', 'done' => 9];
        });
        $report = $this->createStub(Report::class);
        $report->method('enabled')->willReturn($state['enabled'] ?? true);
        $report->method('failing')->willReturn($state['failing'] ?? false);
        $report->method('lines')->willReturn(['compression: …', 'conversion:    ' . ($state['conversion'] ?? 'READY')]);
        $report->method('summary')->willReturnCallback(static fn (array $result): string => 'summary of ' . $result['status']);
        return new CommandTester(new Convert($discovery, $run, $report));
    }

    public function testTheCommandIsNamedAndHasItsFourOptions(): void
    {
        $command = new Convert($this->createStub(Discovery::class), $this->createStub(Run::class), $this->createStub(Report::class));

        $this->assertSame('rustprism:convert', $command->getName());
        $this->assertSame(['all', 'path', 'budget', 'format'], array_keys($command->getDefinition()->getOptions()));
    }

    public function testWithoutOptionsTheWaitingPicturesAreConvertedWithoutATimeLimit(): void
    {
        $tester = $this->command();

        $this->assertSame(0, $tester->execute([]));
        $this->assertSame([], $this->searches);
        $this->assertSame([[0.0, null]], $this->runs);
        $this->assertSame("summary of ok\n", $tester->getDisplay());
    }

    public function testAllAddsThePicturesOfTheConfiguredFoldersFirst(): void
    {
        $tester = $this->command();

        $tester->execute(['--all' => true]);

        $this->assertSame([[null, null]], $this->searches);
        $this->assertSame("found 12 pictures, added 10 rows to the work list\nsummary of ok\n", $tester->getDisplay());
    }

    public function testAPathAFormatAndABudgetArePassedOn(): void
    {
        $tester = $this->command(['found' => ['found' => 3, 'added' => 1, 'full' => true]]);

        $tester->execute(['--path' => 'wysiwyg/banners', '--format' => 'avif', '--budget' => '90']);

        $this->assertSame([['wysiwyg/banners', ['avif']]], $this->searches);
        $this->assertSame([[90.0, ['avif']]], $this->runs);
        $this->assertStringContainsString(
            'found 3 pictures, added 1 rows to the work list; the work list is full (rustprism/compression/row_cap)',
            $tester->getDisplay()
        );
    }

    public function testEveryListIsShownWhenAskedForDetail(): void
    {
        $tester = $this->command();

        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertSame("... 8 converted, 1 skipped, 0 failed\nsummary of ok\n", $tester->getDisplay());
    }

    public function testOptionsThatMakeNoSenseEndTheCommandBeforeAnythingIsDone(): void
    {
        foreach ([['--format' => 'gif'], ['--budget' => 'soon'], ['--budget' => '-1']] as $options) {
            $tester = $this->command();

            $this->assertSame(1, $tester->execute($options + ['--all' => true]));
        }
        $this->assertSame([], $this->searches);
        $this->assertSame([], $this->runs);
    }

    public function testNothingIsDoneWhileSwitchedOffOrNotReady(): void
    {
        $off = $this->command(['enabled' => false, 'conversion' => 'OFF: no copies are made']);
        $this->assertSame(1, $off->execute(['--all' => true]));
        $this->assertSame("conversion:    OFF: no copies are made\n", $off->getDisplay());

        $failing = $this->command(['failing' => true, 'conversion' => 'NOT READY: binary missing']);
        $this->assertSame(1, $failing->execute([]));
        $this->assertSame("conversion:    NOT READY: binary missing\n", $failing->getDisplay());
        $this->assertSame([], $this->searches);
        $this->assertSame([], $this->runs);
    }

    public function testARunThatCouldNotWorkIsAFailure(): void
    {
        foreach (['locked', 'stopped', 'not_ready'] as $status) {
            $tester = $this->command(['result' => ['status' => $status]]);

            $this->assertSame(1, $tester->execute([]));
            $this->assertSame('summary of ' . $status . "\n", $tester->getDisplay());
        }
    }
}
