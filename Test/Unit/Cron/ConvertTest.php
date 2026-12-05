<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Cron;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Storeframe\Rustprism\Cron\Convert;
use Storeframe\Rustprism\Model\Copy\Conditions;
use Storeframe\Rustprism\Model\Copy\Run;

/**
 * The background job: its budget, what it does while switched off, and how it is scheduled.
 */
class ConvertTest extends TestCase
{
    /**
     * @var list<array{float, mixed, mixed}> the runs that were asked for
     */
    private array $runs = [];

    /**
     * @var list<string>
     */
    private array $logged = [];

    /**
     * @param bool $enabled
     * @param array<string, mixed> $result what a run answers
     * @return Convert
     */
    private function job(bool $enabled, array $result = ['status' => 'ok']): Convert
    {
        $conditions = $this->createStub(Conditions::class);
        $conditions->method('enabled')->willReturn($enabled);
        $run = $this->createStub(Run::class);
        $run->method('execute')->willReturnCallback(function (...$arguments) use ($result): array {
            $this->runs[] = $arguments;
            return $result;
        });
        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            /**
             * @param list<string> $lines
             */
            public function __construct(private array &$lines)
            {
            }

            /**
             * @inheritdoc
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        return new Convert($conditions, $run, $logger);
    }

    public function testTheJobWorksForFourMinutes(): void
    {
        $this->job(true)->execute();

        $this->assertSame([[240.0, null, null]], $this->runs);
        $this->assertSame([], $this->logged);
    }

    public function testWhileSwitchedOffTheJobDoesNothing(): void
    {
        $this->job(false)->execute();

        $this->assertSame([], $this->runs);
    }

    public function testARunThatFoundTheLockHeldIsNoNews(): void
    {
        $this->job(true, ['status' => 'locked', 'reason' => 'another run is at work'])->execute();

        $this->assertSame([], $this->logged);
    }

    public function testARunThatCouldNotWorkIsLoggedWithItsReason(): void
    {
        $this->job(true, ['status' => 'not_ready', 'reason' => 'binary missing: /x'])->execute();
        $this->job(true, ['status' => 'stopped', 'reason' => 'the program refused the job list: usage'])->execute();

        $this->assertSame([
            'warning: Rustprism: no copies were made: binary missing: /x',
            'warning: Rustprism: no copies were made: the program refused the job list: usage',
        ], $this->logged);
    }

    public function testTheJobRunsEveryFiveMinutesInAGroupOfItsOwnInASeparateProcess(): void
    {
        $etc = dirname(__DIR__, 3) . '/etc/';
        $crontab = simplexml_load_file($etc . 'crontab.xml');
        $groups = simplexml_load_file($etc . 'cron_groups.xml');

        $this->assertCount(1, $crontab->group);
        $this->assertSame('storeframe_rustprism', (string) $crontab->group['id']);
        $this->assertNotSame('default', (string) $crontab->group['id']);
        $this->assertCount(1, $crontab->group->job);
        $this->assertSame(Convert::class, (string) $crontab->group->job['instance']);
        $this->assertTrue(method_exists(Convert::class, (string) $crontab->group->job['method']));
        $this->assertSame('*/5 * * * *', (string) $crontab->group->job->schedule);
        $this->assertSame('storeframe_rustprism', (string) $groups->group['id']);
        $this->assertSame('1', (string) $groups->group->use_separate_process);
        $this->assertLessThan(300.0, Convert::BUDGET + 30.0, 'a run has ended before the next one starts');
    }
}
