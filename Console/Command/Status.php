<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Console\Command;

use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Copy\Walker;
use Storeframe\Rustprism\Model\Readiness;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento rustprism:status — the binary check, the settings, the pictures, copies and markers in
 * numbers (counted from the files in one walk of the media directory) and the last run. Read-only.
 * Exit code 1 when making copies is on and a check it needs fails, or the status cannot be read;
 * 0 otherwise, also while switched off.
 */
class Status extends Command
{
    /**
     * @param Readiness $readiness
     * @param Binary $binary
     * @param Settings $settings
     * @param Walker $walker
     * @param Run $run
     */
    public function __construct(
        private readonly Readiness $readiness,
        private readonly Binary $binary,
        private readonly Settings $settings,
        private readonly Walker $walker,
        private readonly Run $run
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('rustprism:status')
            ->setDescription('Show the rustprism binary check, the settings, the copies in numbers and the last run');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $this->show($output);
        } catch (\Throwable $e) {
            $output->writeln('status:        unavailable: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * Writes the status and answers the exit code.
     *
     * @param OutputInterface $output
     * @return int
     */
    private function show(OutputInterface $output): int
    {
        $binaryProblem = $this->readiness->binaryProblem();
        $storageProblem = $this->readiness->storageProblem();
        $enabled = $this->settings->enabled();
        $formats = $this->settings->formats();
        $output->writeln('binary:        ' . $this->binary->path());
        $output->writeln('version:       ' . ($this->binary->version() ?? 'unavailable')
            . ' (accepted: ' . Binary::ACCEPTED_VERSION . ')');
        $output->writeln('binary check:  ' . ($binaryProblem ?? 'ok'));
        $output->writeln('storage:       ' . ($storageProblem ?? 'ok'));
        $output->writeln('compression:   ' . ($enabled ? 'on' : 'off') . ' (' . Settings::XML_PATH_ENABLED . ')'
            . ', formats: ' . ($formats === [] ? 'none' : implode(', ', $formats)));
        $problem = $this->run->problem();
        if (!$enabled) {
            $output->writeln('conversion:    OFF: no copies are made');
        } elseif ($problem !== null) {
            $output->writeln('conversion:    NOT READY: ' . $problem);
        } else {
            $output->writeln('conversion:    READY: a background job makes copies every five minutes');
        }
        $output->writeln('page output:   ' . ($this->settings->outputEnabled() ? 'on' : 'off')
            . ' (' . Settings::XML_PATH_OUTPUT_ENABLED . ', as set for the default store)');
        if ($storageProblem === null) {
            $count = $this->walker->count($formats);
            $output->writeln(sprintf('pictures:      %d (%s)', $count['pictures'], self::megabytes($count['bytes'])));
            foreach ($count['formats'] as $format => $numbers) {
                $output->writeln(sprintf(
                    '%-15s%d copies (%s of originals as %s), %d markers, %d waiting',
                    $format . ':',
                    $numbers['copies'],
                    self::megabytes($numbers['bytes_in']),
                    self::megabytes($numbers['bytes_out']),
                    $numbers['markers'],
                    $numbers['waiting']
                ));
            }
        }
        $last = $this->run->last();
        $output->writeln('last run:      ' . ($last === null
            ? 'none recorded'
            : (string) ($last['time'] ?? '') . ': ' . self::describe($last)));
        return $enabled && $problem !== null ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * The result of a run as one line.
     *
     * @param array<string, mixed> $result what Model/Copy/Run answered or wrote down
     * @return string
     */
    public static function describe(array $result): string
    {
        $status = (string) ($result['status'] ?? '');
        if ($status === 'not_ready' || $status === 'locked') {
            return 'nothing done: ' . ($result['reason'] ?? $status);
        }
        $reasons = [];
        foreach ((array) ($result['reasons'] ?? []) as $reason => $number) {
            $reasons[] = $number . ' ' . $reason;
        }
        $line = sprintf(
            '%d pictures seen, %d converted (%s of originals as %s), %d skipped, %d failed%s, '
            . '%d copies of removed originals removed, %.2f s in the program',
            (int) ($result['seen'] ?? 0),
            (int) ($result['done'] ?? 0),
            self::megabytes((int) ($result['bytes_in'] ?? 0)),
            self::megabytes((int) ($result['bytes_out'] ?? 0)),
            (int) ($result['skipped'] ?? 0),
            (int) ($result['failed'] ?? 0),
            $reasons === [] ? '' : ' (' . implode(', ', $reasons) . ')',
            (int) ($result['removed'] ?? 0),
            (float) ($result['seconds'] ?? 0)
        );
        if ($status === 'stopped') {
            return $line . '; stopped: ' . ($result['reason'] ?? '');
        }
        if (!empty($result['left'])) {
            return $line . '; the time budget ended, the next run goes on'
                . (isset($result['cursor']) ? ' behind ' . $result['cursor'] : '');
        }
        return $line . '; the walk is through';
    }

    /**
     * A number of bytes in megabytes.
     *
     * @param int $bytes
     * @return string
     */
    private static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, '.', '') . ' MB';
    }
}
