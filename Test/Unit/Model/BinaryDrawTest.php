<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * Running the program's draw mode: the arguments, the job list, the pixel cap, the limits and what a
 * stopped run leaves behind.
 */
class BinaryDrawTest extends TestCase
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

    public function testTheJobListGoesToTheDrawModeAndTheAnswerComesBack(): void
    {
        $binary = $this->sandbox->binary();
        $target = $this->sandbox->root . '/a.jpg';
        $jobs = [['source' => '/media/ä/a.jpg', 'sizes' => [['target' => $target, 'width' => 240, 'height' => 300]]]];

        $answer = $binary->draw($jobs);

        $this->assertSame(0, $answer['exit']);
        $this->assertTrue($answer['started']);
        $this->assertFalse($answer['timed_out']);
        $this->assertSame(['jobs' => $jobs], $this->sandbox->lastInput());
        $this->assertSame(['draw', '--max-source-pixels', '25000000'], $this->sandbox->lastArgs());
        $this->assertSame('ok', json_decode($answer['stdout'], true)['results'][0]['status']);
        $this->assertFileExists($target);
    }

    public function testAThreadCountIsPassedOnlyWhenSet(): void
    {
        $this->sandbox->binary()->draw([], 3);

        $this->assertSame(['draw', '--max-source-pixels', '25000000', '--threads', '3'], $this->sandbox->lastArgs());
    }

    public function testAPixelCapLowersTheProgramsOwnAndNeverRaisesIt(): void
    {
        $binary = $this->sandbox->binary();

        $binary->draw([], 0, 1234567);
        $this->assertSame(['draw', '--max-source-pixels', '1234567'], $this->sandbox->lastArgs());

        $binary->draw([], 2, Binary::MAX_SOURCE_PIXELS + 1);
        $this->assertSame(['draw', '--max-source-pixels', '25000000', '--threads', '2'], $this->sandbox->lastArgs());
    }

    public function testWithACapOfNoPixelsTheProgramIsNotStarted(): void
    {
        $binary = $this->sandbox->binary();

        foreach ([0, -5] as $cap) {
            $answer = $binary->draw([], 0, $cap);

            $this->assertSame(-1, $answer['exit']);
            $this->assertFalse($answer['started']);
            $this->assertStringContainsString('memory', $answer['stderr']);
        }
        $this->assertSame(0, $this->sandbox->binaryRuns());
    }

    public function testABinaryWithAProblemIsNotStarted(): void
    {
        $answer = $this->sandbox->binaryWithoutFile()->draw([]);

        $this->assertSame(-1, $answer['exit']);
        $this->assertFalse($answer['started']);
        $this->assertStringStartsWith('binary missing: ', $answer['stderr']);
    }

    public function testAProgramWithoutTheDrawModeAnswersAnErrorExit(): void
    {
        $binary = $this->sandbox->binary();
        $this->sandbox->binaryMode('exit2');

        $answer = $binary->draw([]);

        $this->assertSame(2, $answer['exit']);
        $this->assertTrue($answer['started']);
        $this->assertStringContainsString('job list unreadable', $answer['stderr']);
    }

    /**
     * A job list of two targets in one folder, with files of other owners next to them.
     *
     * @return array{0:array, 1:string, 2:string[]} the jobs, the folder and the files that must stay
     */
    private function twoTargetsAmongOtherFiles(): array
    {
        $folder = $this->sandbox->root . '/media/catalog/product/cache/x';
        mkdir($folder, 0777, true);
        $stay = [
            $folder . '/.a.jpg.424242-0.tmp',
            $folder . '/.a.jpg.' . getmypid() . '-0.tmp',
            $folder . '/.other.jpg.999999-0.tmp',
            $folder . '/a.jpg.tmp',
            $folder . '/kept.jpg',
        ];
        foreach ($stay as $file) {
            file_put_contents($file, 'not of this run');
        }
        $sizes = [['target' => $folder . '/a.jpg'], ['target' => $folder . '/b[1].jpg']];
        return [[['source' => '/a.jpg', 'sizes' => $sizes]], $folder, $stay];
    }

    /**
     * @param string $folder
     * @return string[] the names in the folder, sorted
     */
    private function names(string $folder): array
    {
        $names = array_values(array_diff(scandir($folder), ['.', '..']));
        sort($names);
        return $names;
    }

    public function testAProgramThatHangsIsStoppedAtItsLimitAndItsTemporaryFilesAreRemoved(): void
    {
        $binary = $this->sandbox->binary(drawTimeout: 1.5);
        $this->sandbox->binaryMode('hang');
        [$jobs, $folder, $stay] = $this->twoTargetsAmongOtherFiles();

        $start = microtime(true);
        $answer = $binary->draw($jobs);
        $seconds = microtime(true) - $start;

        $this->assertSame(-1, $answer['exit']);
        $this->assertTrue($answer['timed_out']);
        $this->assertStringContainsString('stopped after 1.5 s', $answer['stderr']);
        $this->assertGreaterThan(1.4, $seconds);
        $this->assertLessThan(4.0, $seconds, 'the caller is not held past the limit');
        $want = array_map('basename', $stay);
        sort($want);
        $this->assertSame($want, $this->names($folder), 'only this run\'s temporary files are removed');
        $this->assertSame(1, $this->sandbox->binaryRuns(), 'the stand-in really started and wrote');
    }

    public function testAProgramThatCrashesLeavesNoTemporaryFiles(): void
    {
        $binary = $this->sandbox->binary();
        $this->sandbox->binaryMode('crash');
        [$jobs, $folder, $stay] = $this->twoTargetsAmongOtherFiles();

        $answer = $binary->draw($jobs);

        $this->assertNotSame(0, $answer['exit']);
        $this->assertFalse($answer['timed_out']);
        $want = array_map('basename', $stay);
        sort($want);
        $this->assertSame($want, $this->names($folder));
    }

    public function testTheLimitIsShortForARequestAndLongForTheCommandLine(): void
    {
        $binary = $this->sandbox->binary();

        $this->assertSame(5.5, $binary->drawLimit(1, true));
        $this->assertSame(12.5, $binary->drawLimit(15, true));
        $this->assertSame(20.0, $binary->drawLimit(30, true));
        $this->assertSame(20.0, $binary->drawLimit(5000, true), 'a request is never held longer');
        $this->assertSame(65.0, $binary->drawLimit(1, false));
        $this->assertSame(5060.0, $binary->drawLimit(1000, false));
    }

    public function testALargeJobListDoesNotBlock(): void
    {
        $binary = $this->sandbox->binary();
        $sizes = [];
        for ($i = 0; $i < 3000; $i++) {
            $sizes[] = ['target' => $this->sandbox->root . '/vanish-' . $i . str_repeat('x', 100) . '.jpg'];
        }

        $answer = $binary->draw([['source' => '/a.jpg', 'sizes' => $sizes]]);

        $this->assertSame(0, $answer['exit']);
        $this->assertCount(3000, json_decode($answer['stdout'], true)['results']);
    }
}
