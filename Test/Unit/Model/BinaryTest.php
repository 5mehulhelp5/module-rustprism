<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\BinaryCheck;
use Storeframe\Rustprism\Model\VarFile;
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

    /**
     * Puts another build with its pin at the binary's path, as an update of the module does.
     *
     * @param Binary $binary
     * @param string $extra what makes the new file differ
     * @return void
     */
    private function replace(Binary $binary, string $extra): void
    {
        $content = file_get_contents($binary->path()) . $extra;
        file_put_contents($binary->path() . '.new', $content);
        chmod($binary->path() . '.new', 0755);
        rename($binary->path() . '.new', $binary->path());
        file_put_contents($binary->path() . '.sha256', hash('sha256', $content) . "  rustprism-x86_64\n");
    }

    public function testTheFullCheckRunsOnceWhileTheFileStaysAsItIs(): void
    {
        $binary = $this->sandbox->binary();

        $this->assertNull($binary->problem());
        $this->assertNull($binary->problem());
        $binary->convert([]);
        $binary->convert([]);

        $this->assertSame(1, $this->sandbox->versionRuns());
        $this->assertSame(2, $this->sandbox->binaryRuns());
    }

    public function testAFileChangedAfterTheCheckIsNotRun(): void
    {
        $binary = $this->sandbox->binary();
        $this->assertNull($binary->problem());
        file_put_contents($binary->path(), "\n# changed\n", FILE_APPEND);

        $answer = $binary->convert([['source' => '/a.jpg', 'target' => '/a.jpg.webp', 'format' => 'webp']]);

        $this->assertSame(-1, $answer['exit']);
        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $answer['stderr']);
        $this->assertSame(0, $this->sandbox->binaryRuns(), 'the changed file was not started');
        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $binary->problem());
    }

    public function testAFileOfTheSameSizeWithAnotherTimeIsCheckedInFull(): void
    {
        $binary = $this->sandbox->binary();
        $this->assertNull($binary->problem());
        $content = (string) file_get_contents($binary->path());
        file_put_contents($binary->path(), str_replace('half a picture', 'half another one', $content));
        touch($binary->path(), time() + 5);

        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $binary->problem());
        $this->assertSame(-1, $binary->convert([])['exit']);
        $this->assertSame(0, $this->sandbox->binaryRuns());
    }

    public function testAnotherBuildWithItsPinIsCheckedInFullAndAccepted(): void
    {
        $binary = $this->sandbox->binary();
        $this->assertNull($binary->problem());
        $this->replace($binary, "\n# another build\n");

        $this->assertNull($binary->problem());
        $this->assertSame(2, $this->sandbox->versionRuns(), 'the new file was asked for its version');
        $this->assertSame(0, $binary->convert([])['exit']);
    }

    public function testAFileThatWentMissingAfterTheCheckIsReported(): void
    {
        $binary = $this->sandbox->binary();
        $this->assertNull($binary->problem());
        unlink($binary->path());

        $this->assertStringStartsWith('binary missing: ', (string) $binary->problem());
        $this->assertSame(-1, $binary->convert([])['exit']);
    }

    public function testAnotherProcessTrustsThePassedCheckOnlyWhileTheFileStaysAsItIs(): void
    {
        $this->assertNull($this->sandbox->binary()->problem());
        $this->assertSame(1, $this->sandbox->versionRuns());

        $next = $this->sandbox->binaryWithoutFile();
        $this->assertNull($next->problem());
        $this->assertSame(1, $this->sandbox->versionRuns(), 'a later process does not start the program to check it');
        $this->assertSame(0, $next->convert([])['exit']);

        $this->replace($next, "\n# another build\n");
        $later = $this->sandbox->binaryWithoutFile();
        $this->assertNull($later->problem());
        $this->assertSame(2, $this->sandbox->versionRuns(), 'a changed file is checked in full again');

        file_put_contents($later->path(), "\n# changed\n", FILE_APPEND);
        $this->assertSame(
            'binary sha256 differs from bin/rustprism-x86_64.sha256',
            $this->sandbox->binaryWithoutFile()->problem()
        );
    }

    public function testAFailedCheckIsNotKeptForAnotherProcess(): void
    {
        $this->assertNotNull($this->sandbox->binary('rustprism 0.0.9')->problem());
        $this->assertNotNull($this->sandbox->binaryWithoutFile()->problem());

        $this->assertSame(2, $this->sandbox->versionRuns());
        $this->assertFileDoesNotExist($this->sandbox->root . '/var/rustprism/binary_check.json');
    }

    public function testAPassedCheckThatCannotBeKeptOrReadIsDoneAgain(): void
    {
        mkdir($this->sandbox->root . '/var/rustprism/binary_check.json', 0777, true);

        $this->assertNull($this->sandbox->binary()->problem());
        $this->assertNull($this->sandbox->binaryWithoutFile()->problem());
        $this->assertSame(2, $this->sandbox->versionRuns());

        rmdir($this->sandbox->root . '/var/rustprism/binary_check.json');
        file_put_contents($this->sandbox->root . '/var/rustprism/binary_check.json', '{"passed": 7}');
        $this->assertNull($this->sandbox->binaryWithoutFile()->problem());
        $this->assertSame(3, $this->sandbox->versionRuns(), 'a kept check of another shape is not trusted');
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
        $binary = new Binary($registrar, new BinaryCheck(new VarFile($this->sandbox->filesystem())), 'riscv64');

        $this->assertNull($binary->architecture());
        $this->assertStringContainsString('no rustprism build for architecture "riscv64"', (string) $binary->problem());
    }

    public function testArm64NamesPickTheAarch64Build(): void
    {
        $registrar = $this->createStub(\Magento\Framework\Component\ComponentRegistrar::class);
        $registrar->method('getPath')->willReturn('/module');
        $check = new BinaryCheck(new VarFile($this->sandbox->filesystem()));

        $this->assertSame('/module/bin/rustprism-aarch64', (new Binary($registrar, $check, 'arm64'))->path());
        $this->assertSame('/module/bin/rustprism-x86_64', (new Binary($registrar, $check, 'AMD64'))->path());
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
