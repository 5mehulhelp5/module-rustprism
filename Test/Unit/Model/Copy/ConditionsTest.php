<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Conditions;
use Storeframe\Rustprism\Model\Copy\LastConversion;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\VarFile;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * Whether copies can be made, and the record of the last run.
 */
class ConditionsTest extends TestCase
{
    /**
     * @var list<string> the checks that were asked, in order
     */
    private array $asked = [];

    /**
     * @param array<string, mixed> $settings
     * @param string|null $storage
     * @param string|null $binary
     * @return Conditions
     */
    private function conditions(array $settings = [], ?string $storage = null, ?string $binary = null): Conditions
    {
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('storageProblem')->willReturnCallback(function () use ($storage): ?string {
            $this->asked[] = 'storage';
            return $storage;
        });
        $readiness->method('binaryProblem')->willReturnCallback(function () use ($binary): ?string {
            $this->asked[] = 'binary';
            return $binary;
        });
        return new Conditions(Shop::settings($settings), $readiness);
    }

    public function testCopiesCanBeMadeWhenEverythingHolds(): void
    {
        $conditions = $this->conditions([Settings::XML_PATH_FORMATS => 'webp,avif']);

        $this->assertTrue($conditions->enabled());
        $this->assertNull($conditions->problem());
        $this->assertSame(['avif', 'webp'], $conditions->formats());
    }

    public function testTheFirstConditionThatFailsIsNamedAndTheBinaryIsAskedLast(): void
    {
        $off = $this->conditions([Settings::XML_PATH_ENABLED => '0'], 'storage', 'binary');
        $this->assertFalse($off->enabled());
        $this->assertSame('making copies is switched off', $off->problem());
        $this->assertSame('no format is chosen', $this->conditions([Settings::XML_PATH_FORMATS => 'gif'], 'storage')->problem());
        $this->assertSame([], $this->asked, 'no check runs while switched off');

        $this->assertSame('media in the database', $this->conditions([], 'media in the database', 'binary missing')->problem());
        $this->assertSame(['storage'], $this->asked);
        $this->assertSame('binary missing', $this->conditions([], null, 'binary missing')->problem());
    }

    public function testTheLastRunIsKeptWithItsTimeAndReadBack(): void
    {
        $sandbox = new Sandbox();
        $last = new LastConversion(new VarFile($sandbox->mediaFilesystem()));

        $this->assertNull($last->read());
        $last->write(['status' => 'ok', 'done' => 3]);

        $read = (new LastConversion(new VarFile($sandbox->mediaFilesystem())))->read();
        $this->assertSame(['ok', 3], [$read['status'], $read['done']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $read['time']);
        $this->assertFileExists($sandbox->root . '/var/rustprism/last_convert.json');
        file_put_contents($sandbox->root . '/var/rustprism/last_convert.json', '{"status":"ok"}');
        $this->assertNull($last->read(), 'a record without a time is none');
        $sandbox->remove();
    }
}
