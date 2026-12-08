<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\SourceLimit;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreFactory;
use Storeframe\Rustprism\Test\Unit\Fixture\InterceptedAdapter;
use Storeframe\Rustprism\Test\Unit\Fixture\Pictures;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\SavePlugin;

/**
 * The module's classes joined to a real build of the program: the job list Model/Batch writes is one
 * the program accepts and draws, and its answer is one Model/Batch reads.
 *
 * Needs a rustprism binary for this machine. It is looked for in RUSTPRISM_TEST_BINARY, then where the
 * module ships it (bin/rustprism-<architecture>), then where the golden comparison leaves its build
 * (Test/golden/.work/bin/rustprism). Without one, and with a build from before the program could draw
 * (DRAWS_SINCE), the tests are skipped.
 */
class RealProgramTest extends TestCase
{
    /** The first version of the program that has the `draw` mode. */
    private const DRAWS_SINCE = '0.5.0';

    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    /**
     * @var Binary
     */
    private Binary $binary;

    protected function setUp(): void
    {
        $module = dirname(__DIR__, 3);
        $machine = strtolower(php_uname('m'));
        $arch = ['amd64' => 'x86_64', 'arm64' => 'aarch64'][$machine] ?? $machine;
        $places = array_filter([
            (string) getenv('RUSTPRISM_TEST_BINARY'),
            $module . '/bin/rustprism-' . $arch,
            $module . '/Test/golden/.work/bin/rustprism',
        ]);
        $found = null;
        foreach ($places as $place) {
            if (is_file($place) && is_readable($place)) {
                $found = $place;
                break;
            }
        }
        if ($found === null) {
            $this->markTestSkipped(
                'No rustprism binary to test against: set RUSTPRISM_TEST_BINARY to a build for this machine, '
                . 'or run Test/golden/run.sh once. Looked in: ' . implode(', ', $places)
            );
        }
        $this->sandbox = new Sandbox();
        $this->binary = $this->sandbox->realBinary($found);
        $problem = $this->binary->problem();
        if ($problem !== null) {
            $this->sandbox->remove();
            $this->markTestSkipped('The rustprism binary at ' . $found . ' cannot be used here: ' . $problem);
        }
        $version = substr((string) $this->binary->version(), strlen('rustprism '));
        if (version_compare($version, self::DRAWS_SINCE, '<')) {
            $this->sandbox->remove();
            $this->markTestSkipped(sprintf(
                'The rustprism binary at %s is version %s, which cannot draw yet (needs %s or newer).',
                $found,
                $version,
                self::DRAWS_SINCE
            ));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox) && is_dir($this->sandbox->root)) {
            $this->sandbox->remove();
        }
    }

    public function testTheJobListOfTheBatchIsDrawnByTheRealProgramAndItsAnswerIsRead(): void
    {
        $core = new CoreFactory();
        $plugin = new SavePlugin();
        $filesystem = $this->sandbox->filesystem();
        $batch = new Batch(
            $this->binary,
            $core,
            new NullLogger(),
            new SourceLimit('756M', 64 * 1024 * 1024),
            true
        );
        $media = $this->sandbox->root . '/media/catalog/product/';
        file_put_contents($media . 'photo.jpg', Pictures::jpeg());
        file_put_contents($media . 'drawing.png', Pictures::png());
        file_put_contents($media . 'broken.jpg', substr(Pictures::jpeg(), 0, 200));
        $rules = [
            ['keepAspectRatio', [true]],
            ['keepFrame', [true]],
            ['keepTransparency', [true]],
            ['constrainOnly', [false]],
            ['backgroundColor', [[255, 255, 255]]],
            ['quality', [80]],
        ];
        $targets = [];
        $sizes = [['photo.jpg', 240, 300], ['photo.jpg', 96, 96], ['drawing.png', 240, 300], ['broken.jpg', 50, 50]];
        foreach ($sizes as $n => [$name, $width, $height]) {
            $adapter = new InterceptedAdapter($filesystem, new NullLogger(), $plugin);
            $adapter->open($media . $name);
            foreach ($rules as [$method, $arguments]) {
                $adapter->$method(...$arguments);
            }
            $targets[$n] = $this->sandbox->target('size' . $n, $name);
            $batch->add(
                $media . $name,
                $targets[$n],
                $width,
                $height,
                $adapter,
                [...$rules, ['resize', [$width, $height]]]
            );
        }

        $this->assertSame([], $batch->flush());

        foreach ([[IMAGETYPE_JPEG, 240, 300], [IMAGETYPE_JPEG, 96, 96], [IMAGETYPE_PNG, 240, 300]] as $n => $want) {
            $this->assertFileExists($targets[$n]);
            $size = getimagesize($targets[$n]);
            $this->assertSame($want, [$size[2], $size[0], $size[1]], $targets[$n]);
            $this->assertSame(0666 & ~umask(), fileperms($targets[$n]) & 0777);
        }
        $this->assertSame(array_slice($targets, 0, 3), $plugin->seen('after'), 'a save hook per file it made');
        $this->assertSame(
            ['save ' . $targets[3]],
            $core->log->lines,
            'the picture the program stopped on went to the framework'
        );
        foreach (array_unique(array_map('dirname', $targets)) as $folder) {
            $this->assertSame([], glob($folder . '/.*.tmp'), 'no temporary file is left');
        }
    }
}
