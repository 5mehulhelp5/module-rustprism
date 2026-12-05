<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * Running the program's convert mode: the arguments, the job list, the priority, the limit and what a
 * stopped run leaves behind.
 */
class BinaryConvertTest extends TestCase
{
    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        mkdir($this->sandbox->root . '/media/rustprism');
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    /**
     * @param string ...$names originals
     * @return list<array<string, mixed>>
     */
    private function jobs(string ...$names): array
    {
        $jobs = [];
        foreach ($names as $name) {
            $jobs[] = [
                'source' => $this->sandbox->media('catalog/product/' . $name),
                'target' => $this->sandbox->root . '/media/rustprism/' . $name . '.webp',
                'format' => 'webp',
                'quality' => 80,
            ];
        }
        return $jobs;
    }

    public function testTheJobListGoesToTheConvertModeAndTheAnswerComesBack(): void
    {
        $binary = $this->sandbox->binary();
        $jobs = $this->jobs('a.jpg', 'b.jpg');

        $answer = $binary->convert($jobs, 3);

        $this->assertSame(0, $answer['exit']);
        $this->assertTrue($answer['started']);
        $this->assertSame(['convert', '--threads', '3'], $this->sandbox->lastArgs());
        $this->assertSame(['jobs' => $jobs], $this->sandbox->lastInput());
        $results = json_decode($answer['stdout'], true)['results'];
        $this->assertSame(['ok', 'ok'], array_column($results, 'status'));
        $this->assertFileExists($jobs[1]['target']);
    }

    public function testWithoutAThreadNumberTheProgramDecides(): void
    {
        $this->sandbox->binary()->convert($this->jobs('a.jpg'));

        $this->assertSame(['convert'], $this->sandbox->lastArgs());
    }

    public function testABinaryWithAProblemIsNotStarted(): void
    {
        $binary = $this->sandbox->binaryWithoutFile();

        $answer = $binary->convert($this->jobs('a.jpg'));

        $this->assertSame(-1, $answer['exit']);
        $this->assertFalse($answer['started']);
        $this->assertStringStartsWith('binary missing: ', $answer['stderr']);
    }

    public function testAJobListThatIsNoJsonIsNotStarted(): void
    {
        $binary = $this->sandbox->binary();

        $answer = $binary->convert([['source' => "\xff", 'target' => '/x']]);

        $this->assertFalse($answer['started']);
        $this->assertStringStartsWith('the job list cannot be written as JSON', $answer['stderr']);
        $this->assertSame(0, $this->sandbox->binaryRuns());
    }

    public function testLowPriorityStartsTheProgramThroughNice(): void
    {
        $nice = array_values(array_filter(['/usr/bin/nice', '/bin/nice'], 'is_executable'));
        if ($nice === []) {
            $this->markTestSkipped('This machine has no nice in /usr/bin or /bin.');
        }
        $own = (int) (explode(' ', substr((string) file_get_contents('/proc/self/stat'), 2 + (int) strrpos(
            (string) file_get_contents('/proc/self/stat'),
            ')'
        )))[16] ?? 0);
        $binary = $this->sandbox->binary();

        $answer = $binary->convert($this->jobs('a.jpg'), 0, null, true);

        $this->assertSame(0, $answer['exit']);
        $this->assertSame(19, $this->sandbox->lastNice());
        $this->assertSame(['convert'], $this->sandbox->lastArgs());

        $binary->convert($this->jobs('b.jpg'));
        $this->assertSame($own, $this->sandbox->lastNice(), 'the priority is lowered only when asked');
    }

    public function testWithoutNiceOnTheMachineTheProgramRunsAsUsual(): void
    {
        $this->sandbox->binary();
        $binary = $this->sandbox->binaryWithoutFile([$this->sandbox->root . '/no-nice', $this->sandbox->root]);

        $answer = $binary->convert($this->jobs('a.jpg'), 0, null, true);

        $this->assertSame(0, $answer['exit']);
        $this->assertTrue($answer['started']);
    }

    public function testAProgramOverItsLimitIsStoppedAndItsTemporaryFilesAreRemoved(): void
    {
        $binary = $this->sandbox->binary();
        $this->sandbox->binaryMode('hang');
        $jobs = $this->jobs('a.jpg', 'b.jpg');
        $kept = $this->sandbox->root . '/media/rustprism/.a.jpg.webp.999999-0.tmp';
        file_put_contents($kept, 'of another run');
        file_put_contents($jobs[0]['target'], 'the copy that was there');

        $start = microtime(true);
        $answer = $binary->convert($jobs, 0, 0.5, true);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertSame(-1, $answer['exit']);
        $this->assertTrue($answer['started']);
        $this->assertStringContainsString('stopped after 0.5 s', $answer['stderr']);
        $this->assertSame([$kept], glob($this->sandbox->root . '/media/rustprism/.*.tmp'));
        $this->assertSame('the copy that was there', file_get_contents($jobs[0]['target']));
    }

    public function testACrashLeavesNoTemporaryFiles(): void
    {
        $binary = $this->sandbox->binary();
        $this->sandbox->binaryMode('crash');

        $answer = $binary->convert($this->jobs('a.jpg'));

        $this->assertNotSame(0, $answer['exit']);
        $this->assertTrue($answer['started']);
        $this->assertSame([], glob($this->sandbox->root . '/media/rustprism/.*.tmp'));
    }

    public function testTheLimitGrowsWithTheNumberOfCopies(): void
    {
        $binary = $this->sandbox->binary();

        $this->assertSame(180.0, $binary->convertLimit(1));
        $this->assertSame(600.0, $binary->convertLimit(8));
    }
}
