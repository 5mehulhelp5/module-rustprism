<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Cron;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Storeframe\Rustprism\Cron\Convert;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * The background job: when it runs, for how long, and what it writes to the log.
 */
class ConvertTest extends TestCase
{
    /**
     * @var list<array<int, mixed>> the arguments of every run
     */
    private array $runs = [];

    /**
     * @var list<string>
     */
    private array $logged = [];

    /**
     * @param bool $enabled
     * @param array<string, mixed>|\Throwable $result what a run answers or throws
     * @return Convert
     */
    private function job(bool $enabled, array|\Throwable $result = ['status' => 'ok']): Convert
    {
        $run = $this->createStub(Run::class);
        $run->method('execute')->willReturnCallback(function (...$arguments) use ($result): array {
            $this->runs[] = $arguments;
            if ($result instanceof \Throwable) {
                throw $result;
            }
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
        return new Convert(Shop::settings([Settings::XML_PATH_ENABLED => $enabled ? '1' : '0']), $run, $logger);
    }

    public function testTheJobWorksForFourMinutes(): void
    {
        $this->job(true)->execute();

        $this->assertSame(240.0, $this->runs[0][0]);
        $this->assertCount(1, $this->runs);
        $this->assertSame([], $this->logged);
    }

    public function testWhileSwitchedOffTheJobDoesNothing(): void
    {
        $this->job(false)->execute();

        $this->assertSame([], $this->runs);
        $this->assertSame([], $this->logged);
    }

    public function testARunThatCouldNotWorkIsLoggedAndAnotherRunAtWorkIsNot(): void
    {
        $this->job(true, ['status' => 'not_ready', 'reason' => 'binary missing: /x'])->execute();
        $this->job(true, ['status' => 'stopped', 'reason' => 'the program refused the job list: x'])->execute();
        $this->job(true, ['status' => 'locked', 'reason' => 'another run is at work'])->execute();
        $this->job(true, new \RuntimeException('the disk is full'))->execute();

        $this->assertSame([
            'warning: Rustprism: no copies were made: binary missing: /x',
            'warning: Rustprism: no copies were made: the program refused the job list: x',
            'warning: Rustprism: no copies were made: the disk is full',
        ], $this->logged);
    }

    public function testTheJobRunsEveryFiveMinutesInASeparateProcessOfItsOwnGroup(): void
    {
        $etc = dirname(__DIR__, 3) . '/etc';
        $crontab = simplexml_load_file($etc . '/crontab.xml');
        $groups = simplexml_load_file($etc . '/cron_groups.xml');

        $this->assertSame('storeframe_rustprism', (string) $crontab->group['id']);
        $this->assertSame(Convert::class, (string) $crontab->group->job['instance']);
        $this->assertSame('execute', (string) $crontab->group->job['method']);
        $this->assertSame('*/5 * * * *', (string) $crontab->group->job->schedule);
        $this->assertSame('storeframe_rustprism', (string) $groups->group['id']);
        $this->assertSame('1', (string) $groups->group->use_separate_process);
    }
}
