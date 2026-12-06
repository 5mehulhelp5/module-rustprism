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

    public function testTheCheckIsDoneOncePerProcess(): void
    {
        $binary = $this->sandbox->binary();

        $this->assertNull($binary->problem());
        $this->assertNull($binary->problem());
        $binary->convert([]);
        $binary->convert([]);

        $this->assertSame(1, $this->sandbox->versionRuns());
        $this->assertSame(2, $this->sandbox->binaryRuns());
        $this->assertDirectoryDoesNotExist($this->sandbox->root . '/var/rustprism', 'nothing is kept on disk');
    }

    public function testAnotherProcessChecksAgain(): void
    {
        $this->assertNull($this->sandbox->binary()->problem());
        $next = $this->sandbox->binaryWithoutFile();
        file_put_contents($next->path(), "\n# changed\n", FILE_APPEND);

        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $next->problem());
        $this->assertSame(-1, $next->convert([])['exit']);
        $this->assertSame(1, $this->sandbox->versionRuns(), 'a changed file is not started, not even for its version');
        $this->assertSame(0, $this->sandbox->binaryRuns());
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
        // phpcs:ignore Magento2.Security.InsecureFunction -- a PHP without proc_open has to be another process
        $run = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=proc_open', '-d', 'display_errors=stderr', $script, $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        // phpcs:ignore Magento2.Security.InsecureFunction -- waits for the process started above
        $this->assertSame(0, proc_close($run), $err . $out);
        return json_decode((string) $out, true);
    }

    public function testWithoutProcOpenTheBinaryHasAProblemAndNothingIsThrown(): void
    {
        $said = $this->withoutProcOpen(
            '$binary = $sandbox->binary();'
            . '$say = [function_exists("proc_open"), $binary->problem(), $binary->version(),'
            . ' $binary->convert([["source" => "/a.jpg", "target" => "/a.jpg.webp", "format" => "webp"]])];'
        );

        $this->assertFalse($said[0], 'the script really ran without proc_open');
        $this->assertSame('PHP cannot start a program: proc_open is disabled', $said[1]);
        $this->assertNull($said[2]);
        $this->assertSame(-1, $said[3]['exit']);
        $this->assertSame('PHP cannot start a program: proc_open is disabled', $said[3]['stderr']);
        $this->assertFalse($said[3]['started']);
    }

    public function testAnErrorExitIsReturnedWithItsMessage(): void
    {
        $binary = $this->sandbox->binary();
        $this->sandbox->binaryMode('exit2');

        $answer = $binary->convert([]);

        $this->assertSame(2, $answer['exit']);
        $this->assertStringContainsString('job list unreadable', $answer['stderr']);
    }

    public function testAProgramStoppedAtTheTimeLimitIsReportedAsThatAndNotAsOneThatFailed(): void
    {
        $binary = $this->sandbox->binary();
        $job = ['source' => '/a.jpg', 'target' => $this->sandbox->root . '/a.jpg.webp', 'format' => 'webp'];
        $this->sandbox->binaryMode('hang');

        $stopped = $binary->convert([$job], 0, 0.3);

        $this->assertTrue($stopped['timed_out']);
        $this->assertTrue($stopped['started']);
        $this->assertSame(-1, $stopped['exit']);
        $this->assertStringContainsString('stopped after 0.3 s', $stopped['stderr']);
        $this->assertLessThan(5.0, $stopped['seconds']);
    }

    public function testAProgramThatEndsByItselfWasNotStoppedAtTheTimeLimit(): void
    {
        $binary = $this->sandbox->binary();
        $job = ['source' => '/poison.jpg', 'target' => $this->sandbox->root . '/poison.jpg.webp', 'format' => 'webp'];

        $this->assertFalse($binary->convert([])['timed_out'], 'a good ending');
        $died = $binary->convert([$job]);
        $this->assertNotSame(0, $died['exit']);
        $this->assertFalse($died['timed_out'], 'killed by a signal of its own');
        $this->sandbox->binaryMode('exit2');
        $this->assertFalse($binary->convert([])['timed_out'], 'an error exit');
        $this->assertFalse($this->sandbox->binaryWithoutFile(['/nowhere/nice'])->convert([])['timed_out']);
    }

    public function testALargeJobListDoesNotBlock(): void
    {
        $binary = $this->sandbox->binary();
        $jobs = [];
        for ($i = 0; $i < 3000; $i++) {
            $name = 'vanish-' . $i . str_repeat('x', 100) . '.jpg';
            $jobs[] = ['source' => '/' . $name, 'target' => $this->sandbox->root . '/' . $name . '.webp',
                'format' => 'webp'];
        }

        $answer = $binary->convert($jobs);

        $this->assertSame(0, $answer['exit']);
        $this->assertCount(3000, json_decode($answer['stdout'], true)['results']);
    }
}
