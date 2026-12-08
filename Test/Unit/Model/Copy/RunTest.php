<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Converter;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\VarFile;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\Kit;

/**
 * One run over the media directory: what is converted, the lock, the budget and the place it goes
 * on from, and the clearing of the copy folder.
 */
class RunTest extends TestCase
{
    /**
     * @var Kit
     */
    private Kit $kit;

    protected function setUp(): void
    {
        $this->kit = new Kit();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    /**
     * @param int $number
     * @return list<string> pictures `wysiwyg/p00.jpg` and so on, in the order of the walk
     */
    private function pictures(int $number): array
    {
        $pictures = [];
        for ($n = 0; $n < $number; $n++) {
            $pictures[] = $this->kit->picture(sprintf('wysiwyg/p%02d.jpg', $n));
        }
        return $pictures;
    }

    public function testEveryPictureWithoutACopyGetsOneAndASecondRunDoesNothing(): void
    {
        $pictures = $this->pictures(20);
        $run = $this->kit->run();

        $first = $run->execute();

        $this->assertSame('ok', $first['status']);
        $this->assertSame([20, 20, false], [$first['seen'], $first['done'], $first['left']]);
        foreach ($pictures as $picture) {
            $this->assertSame('copy', $this->kit->state($picture), $picture);
        }
        $this->assertSame(3, $this->kit->sandbox->binaryRuns(), 'lists of eight on four cores');
        $this->assertNull($this->kit->varFile(Run::CURSOR_FILE));
        $this->assertSame([], $this->kit->locks->held);

        $second = $run->execute();

        $this->assertSame([20, 0, 0, 0], [$second['seen'], $second['done'], $second['skipped'], $second['failed']]);
        $this->assertSame(3, $this->kit->sandbox->binaryRuns(), 'the program is not started for nothing');
    }

    public function testMarkersAreNotTriedAgainUntilTheOriginalIsNewer(): void
    {
        $this->kit->picture('wysiwyg/notsmaller.png');
        $this->kit->picture('wysiwyg/fail.jpg');
        $run = $this->kit->run();

        $first = $run->execute();
        $this->assertSame([1, 1], [$first['skipped'], $first['failed']]);
        $this->assertSame(['failed' => 1, 'not_smaller' => 1], $first['reasons']);
        $second = $run->execute();
        $this->assertSame([0, 0], [$second['skipped'], $second['failed']]);
        $this->assertSame(1, $this->kit->sandbox->binaryRuns());

        $this->kit->picture('wysiwyg/notsmaller.png', Kit::MTIME + 60);
        $third = $run->execute();
        $this->assertSame(1, $third['skipped']);
        $this->assertSame(Kit::MTIME + 60, filemtime($this->kit->copy('wysiwyg/notsmaller.png')));
    }

    public function testMarkersOfAnOlderRuleAreTriedOnceMore(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->picture('wysiwyg/b.jpg');
        $this->kit->writeCopy('wysiwyg/a.jpg', 'webp', '');
        $this->kit->writeCopy('wysiwyg/b.jpg', 'webp', 'a copy');
        $owner = $this->kit->sandbox->root . '/media/optimized/.rustprism';
        file_put_contents($owner, '');
        $run = $this->kit->run();

        $first = $run->execute();

        $this->assertSame(1, $first['retried']);
        $this->assertSame('copy', $this->kit->state('wysiwyg/a.jpg'), 'the marked picture was tried again');
        $this->assertSame('a copy', file_get_contents($this->kit->copy('wysiwyg/b.jpg')), 'a copy stays');
        $this->assertSame('2', file_get_contents($owner));
        $this->assertArrayNotHasKey('retried', $run->execute(), 'once only');
    }

    public function testAReplacedOriginalGetsANewCopy(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->writeCopy('wysiwyg/a.jpg', 'webp', 'the old copy');
        $run = $this->kit->run();
        $this->assertSame(0, $run->execute()['done']);

        $this->kit->picture('wysiwyg/a.jpg', Kit::MTIME + 60, 'a new original');
        $this->assertFalse($this->kit->locator->offered('wysiwyg/a.jpg', 'webp'), 'the old copy is not offered');

        $this->assertSame(1, $run->execute()['done']);
        $this->assertSame('copy', file_get_contents($this->kit->copy('wysiwyg/a.jpg')));
        $this->assertSame(Kit::MTIME + 60, filemtime($this->kit->copy('wysiwyg/a.jpg')));
    }

    public function testEveryConfiguredFormatIsMadeAndOneCanBeNamed(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');

        $this->kit->run([Settings::XML_PATH_FORMATS => 'avif,webp'])->execute();
        $this->assertSame(
            ['copy', 'copy'],
            [$this->kit->state('wysiwyg/a.jpg', 'avif'), $this->kit->state('wysiwyg/a.jpg')]
        );

        $this->kit->picture('wysiwyg/b.jpg');
        $result = $this->kit->run()->execute(0.0, ['avif']);
        $this->assertSame(1, $result['done']);
        $this->assertSame(
            ['copy', 'none'],
            [$this->kit->state('wysiwyg/b.jpg', 'avif'), $this->kit->state('wysiwyg/b.jpg')]
        );
    }

    public function testWithBothFormatsEveryPictureGetsTheQuickOneFirst(): void
    {
        $pictures = $this->pictures(20);
        $run = $this->kit->run([Settings::XML_PATH_FORMATS => 'avif,webp']);
        $this->kit->clock->step = 4.0;
        $states = function (string $format) use ($pictures): array {
            return array_count_values(array_map(fn (string $p): string => $this->kit->state($p, $format), $pictures));
        };
        $flag = $this->kit->sandbox->root . '/media/optimized/.first-pass';

        $first = $run->execute(10.0);

        $this->assertTrue($first['left']);
        $this->assertGreaterThan(0, $states('webp')['copy'] ?? 0);
        $this->assertSame(20, $states('avif')['none'] ?? 0, 'no slow copy before every picture has its quick one');
        $this->assertFileDoesNotExist($flag);

        $runs = 0;
        do {
            $run->execute(10.0);
            if (($states('webp')['copy'] ?? 0) < 20) {
                $this->assertSame(20, $states('avif')['none'] ?? 0);
            }
            $done = ($states('avif')['copy'] ?? 0) === 20;
        } while (!$done && ++$runs < 40);
        $this->assertSame([20, 20], [$states('webp')['copy'], $states('avif')['copy']]);
        $this->assertFileExists($flag);
        $this->assertSame(0, $run->execute()['done'], 'afterwards nothing is left to do');
    }

    public function testAPictureAddedAfterTheFirstWalkGetsTheBestCopyAlone(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $run = $this->kit->run([Settings::XML_PATH_FORMATS => 'avif,webp']);
        $run->execute();
        $this->kit->picture('wysiwyg/new.jpg');
        $run->execute();
        $this->assertSame(
            ['copy', 'none'],
            [$this->kit->state('wysiwyg/new.jpg', 'avif'), $this->kit->state('wysiwyg/new.jpg')]
        );
    }

    public function testTheQuickCopyIsRemovedADayAfterTheBestCopyAndNotMadeAgain(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->picture('wysiwyg/b.jpg');
        $run = $this->kit->run([Settings::XML_PATH_FORMATS => 'avif,webp']);
        $run->execute();
        $this->assertSame(['copy', 'copy'], [$this->kit->state('wysiwyg/a.jpg', 'avif'), $this->kit->state('wysiwyg/a.jpg')]);
        unlink($this->kit->copy('wysiwyg/b.jpg', 'avif'));
        $this->kit->writeCopy('wysiwyg/b.jpg', 'avif', '');

        $this->kit->clock->time = (float) time() + 86400 - 600;
        $this->assertArrayNotHasKey('replaced', $run->execute(), 'not before a day is over');
        $this->assertSame('copy', $this->kit->state('wysiwyg/a.jpg'));

        $this->kit->clock->time = (float) time() + 86400 + 60;
        $late = $run->execute();
        $this->assertSame(1, $late['replaced']);
        $this->assertSame(['copy', 'none'], [$this->kit->state('wysiwyg/a.jpg', 'avif'), $this->kit->state('wysiwyg/a.jpg')]);
        $this->assertSame('copy', $this->kit->state('wysiwyg/b.jpg'), 'without a best copy the quick one stays');

        $again = $run->execute();
        $this->assertSame(0, $again['done'], 'the removed copy is not made again');
        $this->assertSame('none', $this->kit->state('wysiwyg/a.jpg'));
        $webp = $this->kit->walker->count(['avif', 'webp'])['formats']['webp'];
        $this->assertSame([1, 0], [$webp['copies'], $webp['waiting']], 'and it does not count as waiting');
    }

    public function testARunThatUsesUpItsBudgetIsContinuedByTheNextOne(): void
    {
        $pictures = $this->pictures(20);
        $run = $this->kit->run();
        $this->kit->clock->step = 4.0;

        $first = $run->execute(10.0);

        $this->assertSame('ok', $first['status']);
        $this->assertTrue($first['left']);
        $this->assertSame(16, $first['done'], 'two lists fit the budget');
        $this->assertSame($pictures[15], $first['cursor']);
        $this->assertSame(['path' => $pictures[15], 'first' => false], $this->kit->varFile(Run::CURSOR_FILE));
        $this->assertSame('none', $this->kit->state($pictures[16]));

        $this->kit->clock->step = 0.0;
        $second = $run->execute(10.0);

        $this->assertFalse($second['left']);
        $this->assertSame([4, 4], [$second['seen'], $second['done']], 'only what is behind the place is looked at');
        $this->assertNull($this->kit->varFile(Run::CURSOR_FILE));
        $this->assertSame('copy', $this->kit->state($pictures[19]));
    }

    public function testAWalkWithNothingToDoAlsoEndsAtItsBudgetAndIsContinued(): void
    {
        for ($n = 0; $n < 2500; $n++) {
            $path = sprintf('wysiwyg/%04d.jpg', $n);
            $this->kit->picture($path);
            $this->kit->writeCopy($path);
        }
        $run = $this->kit->run();
        $this->kit->clock->step = 6.0;

        $first = $run->execute(10.0);

        $this->assertTrue($first['left']);
        $this->assertSame(2000, $first['seen'], 'the clock is looked at every thousand pictures');
        $this->assertSame('wysiwyg/1999.jpg', $first['cursor']);
        $this->kit->clock->step = 0.0;
        $second = $run->execute(10.0);
        $this->assertSame([500, false], [$second['seen'], $second['left']]);
        $this->assertSame(0, $this->kit->sandbox->binaryRuns());
    }

    public function testOneFolderCanBeConvertedWithoutTouchingThePlaceOfTheWalk(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->picture('catalog/product/b.jpg');
        $this->kit->writeCopy('wysiwyg/orphan.jpg');
        mkdir($this->kit->sandbox->root . '/var/rustprism');
        $cursor = $this->kit->sandbox->root . '/var/rustprism/' . Run::CURSOR_FILE;
        file_put_contents($cursor, json_encode(['path' => 'catalog/product/b.jpg']));

        $result = $this->kit->run()->execute(0.0, null, 'wysiwyg');

        $this->assertSame([1, 1, 0], [$result['seen'], $result['done'], $result['removed']]);
        $this->assertSame('none', $this->kit->state('catalog/product/b.jpg'));
        $this->assertFileExists($cursor);
        $this->assertFileExists(
            $this->kit->copy('wysiwyg/orphan.jpg'),
            'the copy folder is cleared by whole walks only'
        );
    }

    public function testAWalkThatIsThroughClearsTheCopyFolderOfRemovedOriginals(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->writeCopy('wysiwyg/gone.jpg');
        $this->kit->writeCopy('wysiwyg/gone.jpg', 'avif', 'copy');

        $result = $this->kit->run()->execute();

        $this->assertSame(2, $result['removed']);
        $this->assertFileDoesNotExist($this->kit->copy('wysiwyg/gone.jpg'));
        $this->assertSame('copy', $this->kit->state('wysiwyg/a.jpg'));
    }

    public function testASecondRunFindsTheLockHeldAndEnds(): void
    {
        $this->pictures(1);
        $this->kit->locks->held[Run::LOCK] = true;

        $result = $this->kit->run()->execute();

        $this->assertSame('locked', $result['status']);
        $this->assertSame(0, $this->kit->sandbox->binaryRuns());
        $this->assertSame(
            ['lock ' . Run::LOCK . ' 0'],
            $this->kit->locks->calls,
            'it does not wait and does not unlock'
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    private static function conditions(): array
    {
        return [
            'switched off' => [[Settings::XML_PATH_ENABLED => '0'], 'making copies is switched off'],
            'no format' => [[Settings::XML_PATH_FORMATS => ''], 'no format is chosen'],
            'an unknown format' => [[Settings::XML_PATH_FORMATS => 'jxl'], 'no format is chosen'],
            'media in the database' => [['system/media_storage_configuration/media_storage' => '1'],
                'media files are kept in the database'],
        ];
    }

    public function testWithoutItsConditionsARunDoesNothing(): void
    {
        $this->pictures(1);
        foreach (self::conditions() as $case => [$settings, $reason]) {
            $result = $this->kit->run($settings)->execute();

            $this->assertSame(['status' => 'not_ready', 'reason' => $reason], $result, $case);
        }
        $this->assertSame([], $this->kit->locks->calls);
        $this->assertSame(0, $this->kit->sandbox->binaryRuns());
    }

    public function testABinaryProblemMeansNothingIsDone(): void
    {
        $pictures = $this->pictures(1);
        file_put_contents($this->kit->binary->path(), "\n# changed\n", FILE_APPEND);

        $result = $this->kit->run()->execute();

        $this->assertSame('not_ready', $result['status']);
        $this->assertSame('binary sha256 differs from bin/rustprism-x86_64.sha256', $result['reason']);
        $this->assertSame('none', $this->kit->state($pictures[0]));
    }

    public function testAProgramThatStopsWorkingEndsTheRunWhereItIs(): void
    {
        $pictures = $this->pictures(20);
        $this->kit->sandbox->binaryMode('exit2');

        $result = $this->kit->run()->execute();

        $this->assertSame('stopped', $result['status']);
        $this->assertStringStartsWith('the program refused the job list', $result['reason']);
        $this->assertSame(1, $this->kit->sandbox->binaryRuns());
        $this->assertSame('none', $this->kit->state($pictures[0]));
        $this->assertNull(
            $this->kit->varFile(Run::CURSOR_FILE),
            'nothing was finished, so the next run starts at the beginning'
        );
        $this->assertSame([], $this->kit->locks->held);
    }

    public function testAPictureTheProgramDiesOnCostsTheOthersNothing(): void
    {
        $pictures = $this->pictures(5);
        $this->kit->picture('wysiwyg/poison.jpg');
        $run = $this->kit->run();

        $result = $run->execute();

        $this->assertSame('ok', $result['status']);
        $this->assertSame([5, 1], [$result['done'], $result['failed']]);
        $this->assertSame('marker', $this->kit->state('wysiwyg/poison.jpg'));
        foreach ($pictures as $picture) {
            $this->assertSame('copy', $this->kit->state($picture), $picture);
        }
        $this->assertSame(7, $this->kit->sandbox->binaryRuns(), 'the list once, then each picture alone');
        $run->execute();
        $this->assertSame(7, $this->kit->sandbox->binaryRuns(), 'the marker keeps the picture out of later runs');
    }

    public function testAfterABadListAtLeastOnePictureIsHandledWhateverTheBudget(): void
    {
        $this->kit->picture('wysiwyg/a/poison.jpg');
        $pictures = $this->pictures(3);
        $run = $this->kit->run();
        $this->kit->clock->step = 6.0;

        $first = $run->execute(10.0);

        $this->assertTrue($first['left']);
        $this->assertSame([0, 1], [$first['done'], $first['failed']]);
        $this->assertSame('marker', $this->kit->state('wysiwyg/a/poison.jpg'));
        $this->assertSame('none', $this->kit->state($pictures[0]));
        $this->kit->clock->step = 0.0;
        $second = $run->execute(10.0);
        $this->assertFalse($second['left']);
        $this->assertSame([3, 0], [$second['done'], $second['failed']]);
    }

    public function testAPictureStoppedBecauseTheBudgetEndedIsHandedOverAgainWithTheProgramsOwnLimit(): void
    {
        $picture = $this->kit->picture('wysiwyg/slow.jpg');
        $nothing = ['done' => 0, 'skipped' => 0, 'failed' => 0, 'missing' => 0, 'bytes_in' => 0, 'bytes_out' => 0,
            'seconds' => 0.0, 'reasons' => []];
        $lists = [];
        $converter = $this->createStub(Converter::class);
        $converter->method('threads')->willReturn(2);
        $converter->method('convert')->willReturnCallback(
            function (array $jobs, ?float $limit = null) use (&$lists, $nothing): array {
                $lists[] = [count($jobs), $limit];
                return ['status' => $limit === null ? 'ok' : 'retry', 'done' => (int) ($limit === null)] + $nothing;
            }
        );
        $filesystem = $this->kit->sandbox->mediaFilesystem();
        $run = new Run(
            Shop::settings(),
            new Readiness(Shop::config(), $this->kit->binary, $filesystem),
            $this->kit->locks,
            $this->kit->walker,
            $this->kit->locator,
            $converter,
            new VarFile($filesystem),
            $this->kit->clock
        );

        $result = $run->execute(10.0);

        $this->assertSame(
            [[1, 40.0], [1, null]],
            $lists,
            'what is left of the budget and half a minute, then the limit of the program'
        );
        $this->assertSame(['ok', 1, 0], [$result['status'], $result['done'], $result['failed']]);
        $this->assertFalse($result['left']);
        $this->assertSame('none', $this->kit->state($picture), 'the stand-in wrote nothing, and neither did the run');
    }

    public function testAFolderOfThatNameThatSomethingElseMadeIsNotUsedAndNotCleared(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $foreign = $this->kit->writeCopy('wysiwyg/gone.jpg');
        unlink($this->kit->sandbox->root . '/media/optimized/.rustprism');

        $result = $this->kit->run()->execute();

        $this->assertSame('not_ready', $result['status']);
        $this->assertStringContainsString('not this module', $result['reason']);
        $this->assertFileExists($foreign);
        $this->assertSame('none', $this->kit->state('wysiwyg/a.jpg'));
    }

    public function testTheFirstRunMarksTheFolderAsItsOwn(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');

        $result = $this->kit->run()->execute();

        $this->assertSame('ok', $result['status']);
        $this->assertFileExists($this->kit->sandbox->root . '/media/optimized/.rustprism');
        $this->assertSame('copy', $this->kit->state('wysiwyg/a.jpg'));
    }

    public function testAFolderUnderTheFormerNameIsTakenOverWithItsCopies(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->sandbox->media('rustprism/wysiwyg/a.jpg.webp', 'made before', Kit::MTIME);

        $result = $this->kit->run()->execute();

        $this->assertSame('ok', $result['status'], json_encode($result));
        $this->assertSame(0, $result['done']);
        $this->assertDirectoryDoesNotExist($this->kit->sandbox->root . '/media/rustprism');
        $this->assertSame('made before', file_get_contents($this->kit->copy('wysiwyg/a.jpg')));
        $this->assertFileExists($this->kit->sandbox->root . '/media/optimized/.rustprism');
    }

    public function testTheLastRunIsWrittenDownAndProgressIsReported(): void
    {
        $this->pictures(9);
        $this->kit->picture('wysiwyg/refuse-animated.png');
        $seen = [];

        $result = $this->kit->run()->execute(0.0, null, null, function (array $totals) use (&$seen): void {
            $seen[] = $totals['done'];
        });

        $this->assertSame([8, 9], $seen);
        $last = $this->kit->run()->last();
        $this->assertSame('ok', $last['status']);
        $this->assertSame([10, 9, 1], [$last['seen'], $last['done'], $last['skipped']]);
        $this->assertSame(['animated' => 1], $last['reasons']);
        $this->assertSame(['webp'], $last['formats']);
        $this->assertSame(gmdate('c', 2_000_000), $last['time']);
        $this->assertSame($result['done'], $last['done']);
    }

    public function testTheUnlockHappensAlsoWhenTheWorkThrows(): void
    {
        $this->pictures(1);
        chmod($this->kit->sandbox->root . '/media/wysiwyg', 0000);
        try {
            $this->kit->run()->execute();
        } finally {
            chmod($this->kit->sandbox->root . '/media/wysiwyg', 0777);
        }

        $this->assertSame([], $this->kit->locks->held);
    }
}
