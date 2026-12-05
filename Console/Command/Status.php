<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Console\Command;

use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Report;
use Storeframe\Rustprism\Model\LastRun;
use Storeframe\Rustprism\Model\Readiness;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento rustprism:status — the binary check, the setting, the storage, adapter and plugin checks, the
 * counts of the last process that handed pictures to the program, and the AVIF and WebP copies: what is
 * switched on, whether copies can be made, the work list in numbers and the last run. Read-only.
 * Exit code 1 when a setting is on and a check it needs fails (resizing: the framework then draws every
 * picture; copies: none are made); 0 otherwise, also while switched off.
 */
class Status extends Command
{
    /**
     * @param Readiness $readiness
     * @param Binary $binary
     * @param LastRun $lastRun
     * @param Report $report
     */
    public function __construct(
        private readonly Readiness $readiness,
        private readonly Binary $binary,
        private readonly LastRun $lastRun,
        private readonly Report $report
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('rustprism:status')
            ->setDescription('Show the rustprism binary check, the settings, the last resize run and the copies');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $problems = [
            'binary check: ' => $this->readiness->binaryProblem(),
            'storage:      ' => $this->readiness->storageProblem(),
            'image adapter:' => $this->readiness->adapterProblem(),
            'image object: ' => $this->readiness->imageHookProblem(),
        ];
        $enabled = $this->readiness->enabled();
        $threads = $this->readiness->threads();
        $output->writeln('binary:        ' . $this->binary->path());
        try {
            $version = $this->binary->version();
        } catch (\Throwable $e) {
            $version = null;
        }
        $output->writeln('version:       ' . ($version ?? 'unavailable')
            . ' (accepted: ' . Binary::ACCEPTED_VERSION . ')');
        $output->writeln('binary check:  ' . ($problems['binary check: '] ?? 'ok'));
        $output->writeln('setting:       ' . ($enabled ? 'on' : 'off') . ' (' . Readiness::XML_PATH_ENABLED . ')'
            . ', threads: ' . ($threads > 0 ? $threads : 'all cores, a web request at most 4'));
        $output->writeln('storage:       ' . ($problems['storage:      '] ?? 'ok'));
        $output->writeln('image adapter: ' . ($problems['image adapter:'] ?? 'ok'));
        $output->writeln('image object:  ' . ($problems['image object: '] ?? 'ok'));
        $failed = array_filter($problems) !== [];
        if (!$enabled) {
            $output->writeln('result:        OFF: the framework draws every picture');
        } elseif ($failed) {
            $output->writeln('result:        NOT ACTIVE: the framework draws every picture');
        } else {
            $output->writeln('result:        ACTIVE: the program draws JPEG and PNG product pictures');
        }
        $output->writeln('last run:      ' . $this->lastRun());
        $copiesFailing = false;
        try {
            $output->writeln($this->report->lines());
            $copiesFailing = $this->report->failing();
        } catch (\Throwable $e) {
            $output->writeln('compression:   unavailable: ' . $e->getMessage());
        }
        return ($enabled && $failed) || $copiesFailing ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * The last run's counts as one line.
     *
     * @return string
     */
    private function lastRun(): string
    {
        $run = $this->lastRun->read();
        if ($run === null) {
            return 'none recorded';
        }
        return sprintf(
            '%s: %d pictures asked, %d drawn by the program, %d handed to the framework '
            . '(%d refused, %d failed, %d missing), %d originals with an error, %.2f s in the program',
            (string) $run['time'],
            (int) ($run['asked'] ?? 0),
            (int) ($run['drawn'] ?? 0),
            (int) ($run['by_core'] ?? 0),
            (int) ($run['refused'] ?? 0),
            (int) ($run['failed'] ?? 0),
            (int) ($run['missing'] ?? 0),
            (int) ($run['errors'] ?? 0),
            (float) ($run['seconds'] ?? 0)
        );
    }
}
