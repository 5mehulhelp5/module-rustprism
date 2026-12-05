<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * Finding, checking and running the binary, with a stand-in script in a temporary module folder.
 */
class BinaryTest extends TestCase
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

    public function testAMissingBinaryIsReportedAndNothingIsRun(): void
    {
        $binary = $this->sandbox->binaryWithoutFile();

        $this->assertStringStartsWith('binary missing: ', (string) $binary->problem());
        $this->assertStringEndsWith('/bin/rustprism-x86_64', (string) $binary->problem());
        $this->assertNull($binary->version());
    }

    public function testAHealthyBinaryHasNoProblem(): void
    {
        $binary = $this->sandbox->binary();

        $this->assertNull($binary->problem());
        $this->assertSame(Binary::ACCEPTED_VERSION, $binary->version());
    }

    public function testAChangedBinaryIsRefused(): void
    {
        $binary = $this->sandbox->binary();
        file_put_contents($binary->path(), "\n# changed\n", FILE_APPEND);

        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $binary->problem());
    }

    public function testAChangedBinaryIsNotRunForItsVersion(): void
    {
        $binary = $this->sandbox->binary();
        file_put_contents($binary->path(), "\n# changed\n", FILE_APPEND);

        $this->assertNull($binary->version());
    }

    public function testAMissingPinIsRefused(): void
    {
        $binary = $this->sandbox->binary();
        unlink($binary->path() . '.sha256');

        $this->assertSame('bin/rustprism-x86_64.sha256 missing or invalid', $binary->problem());
    }

    public function testABinaryThatIsNotExecutableIsRefused(): void
    {
        $binary = $this->sandbox->binary();
        chmod($binary->path(), 0644);

        $this->assertStringStartsWith('binary not executable: ', (string) $binary->problem());
    }

    public function testAnotherVersionIsRefused(): void
    {
        $binary = $this->sandbox->binary('rustprism 0.0.9');

        $this->assertSame(
            'binary version "rustprism 0.0.9" is not the accepted "' . Binary::ACCEPTED_VERSION . '"',
            $binary->problem()
        );
    }

    public function testAnUnknownArchitectureIsRefused(): void
    {
        $registrar = $this->createStub(\Magento\Framework\Component\ComponentRegistrar::class);
        $registrar->method('getPath')->willReturn($this->sandbox->root . '/module');
        $binary = new Binary($registrar, 'riscv64');

        $this->assertNull($binary->architecture());
        $this->assertStringContainsString('no rustprism build for architecture "riscv64"', (string) $binary->problem());
    }

    public function testArm64NamesPickTheAarch64Build(): void
    {
        $registrar = $this->createStub(\Magento\Framework\Component\ComponentRegistrar::class);
        $registrar->method('getPath')->willReturn('/module');

        $this->assertSame('/module/bin/rustprism-aarch64', (new Binary($registrar, 'arm64'))->path());
        $this->assertSame('/module/bin/rustprism-x86_64', (new Binary($registrar, 'AMD64'))->path());
    }

    public function testTheJobListGoesToStandardInputAndTheAnswerComesBack(): void
    {
        $binary = $this->sandbox->binary();
        $target = $this->sandbox->root . '/a.jpg';
        $jobs = [['source' => '/media/ä/a.jpg', 'sizes' => [['target' => $target, 'width' => 240, 'height' => 300]]]];

        $answer = $binary->draw($jobs);

        $this->assertSame(0, $answer['exit']);
        $this->assertSame(['jobs' => $jobs], $this->sandbox->lastInput());
        $this->assertSame([], $this->sandbox->lastArgs());
        $this->assertSame('ok', json_decode($answer['stdout'], true)['results'][0]['status']);
        $this->assertFileExists($target);
    }

    public function testAThreadCountIsPassedOnlyWhenSet(): void
    {
        $binary = $this->sandbox->binary();

        $binary->draw([], 3);

        $this->assertSame(['--threads', '3'], $this->sandbox->lastArgs());
    }

    /**
     * Runs a script in a PHP that has proc_open disabled and returns what it printed as JSON.
     *
     * @param string $body statements; `$sandbox` is a Sandbox and `$say` the value to print
     * @return mixed
     */
    private function withoutProcOpen(string $body)
    {
        $autoload = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2)
            . '/autoload.php';
        $script = $this->sandbox->root . '/without-proc-open.php';
        file_put_contents($script, '<?php require $argv[1];'
            . '$sandbox = new \\' . Sandbox::class . '();'
            . 'try {' . $body . ' echo json_encode($say); } finally { $sandbox->remove(); }');
        $run = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=proc_open', '-d', 'display_errors=stderr', $script, $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($run), $err . $out);
        return json_decode((string) $out, true);
    }

    public function testWithoutProcOpenTheBinaryHasAProblemAndNothingIsThrown(): void
    {
        $said = $this->withoutProcOpen(
            '$binary = $sandbox->binary();'
            . '$say = [function_exists("proc_open"), $binary->problem(), $binary->version(),'
            . ' $binary->draw([["source" => "/a.jpg", "sizes" => []]])];'
        );

        $this->assertFalse($said[0], 'the script really ran without proc_open');
        $this->assertSame('PHP cannot start a program: proc_open is disabled', $said[1]);
        $this->assertNull($said[2]);
        $this->assertSame(-1, $said[3]['exit']);
        $this->assertSame('PHP cannot start a program: proc_open is disabled', $said[3]['stderr']);
    }

    public function testAPixelCapIsPassedOnlyWhenGiven(): void
    {
        $binary = $this->sandbox->binary();

        $binary->draw([], 0, 1234567);
        $this->assertSame(['--max-source-pixels', '1234567'], $this->sandbox->lastArgs());

        $binary->draw([], 2, 0);
        $this->assertSame(['--threads', '2', '--max-source-pixels', '0'], $this->sandbox->lastArgs());

        $binary->draw([], 0, null);
        $this->assertSame([], $this->sandbox->lastArgs());
    }

    public function testAnErrorExitIsReturnedWithItsMessage(): void
    {
        $binary = $this->sandbox->binary();
        $this->sandbox->binaryMode('exit2');

        $answer = $binary->draw([]);

        $this->assertSame(2, $answer['exit']);
        $this->assertStringContainsString('job list unreadable', $answer['stderr']);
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
