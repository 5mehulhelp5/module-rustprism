<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Console\Command;

use Storeframe\Rustprism\Model\Copy\Discovery;
use Storeframe\Rustprism\Model\Copy\Report;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento rustprism:convert — fills the work list by hand and works on it, as the background job does.
 *
 * Without options it converts what is waiting. `--all` first adds every picture of the configured media
 * folders, `--path` the pictures of one media folder or one file. `--budget` ends the run after that
 * many seconds, `--format` keeps it to one format, also one that is not among the configured ones.
 * Exit code 0 when the run worked, 1 when it could not (switched off, a failed condition, another run
 * at work, an option that makes no sense).
 */
class Convert extends Command
{
    private const OPTION_ALL = 'all';
    private const OPTION_PATH = 'path';
    private const OPTION_BUDGET = 'budget';
    private const OPTION_FORMAT = 'format';

    /**
     * @param Discovery $discovery
     * @param Run $run
     * @param Report $report
     */
    public function __construct(
        private readonly Discovery $discovery,
        private readonly Run $run,
        private readonly Report $report
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('rustprism:convert')
            ->setDescription('Make the AVIF and WebP copies that are waiting in the rustprism work list')
            ->addOption(
                self::OPTION_ALL,
                null,
                InputOption::VALUE_NONE,
                'First add every picture of the configured media folders'
            )
            ->addOption(
                self::OPTION_PATH,
                null,
                InputOption::VALUE_REQUIRED,
                'First add the pictures of this folder or file under the media directory'
            )
            ->addOption(
                self::OPTION_BUDGET,
                null,
                InputOption::VALUE_REQUIRED,
                'Seconds to work; 0 for until the list is done',
                '0'
            )
            ->addOption(
                self::OPTION_FORMAT,
                null,
                InputOption::VALUE_REQUIRED,
                'Only this format: ' . implode(' or ', Settings::FORMATS)
            );
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption(self::OPTION_FORMAT);
        if ($format !== null && !in_array($format, Settings::FORMATS, true)) {
            $output->writeln('unknown format "' . $format . '": ' . implode(' or ', Settings::FORMATS));
            return Command::FAILURE;
        }
        $budget = (string) $input->getOption(self::OPTION_BUDGET);
        if (!is_numeric($budget) || (float) $budget < 0) {
            $output->writeln('the budget is a number of seconds, 0 or more');
            return Command::FAILURE;
        }
        if ($this->report->failing() || !$this->report->enabled()) {
            $output->writeln($this->report->conversion());
            return Command::FAILURE;
        }
        $formats = $format === null ? null : [(string) $format];
        $path = $input->getOption(self::OPTION_PATH);
        if ($input->getOption(self::OPTION_ALL) || $path !== null) {
            $found = $this->discovery->add($path === null ? null : (string) $path, $formats);
            $output->writeln(sprintf(
                'found %d pictures, added %d rows to the work list%s',
                $found['found'],
                $found['added'],
                $found['full'] ? '; the work list is full (' . Settings::XML_PATH_ROW_CAP . ')' : ''
            ));
        }
        $progress = static function (array $totals) use ($output): void {
            if ($output->isVerbose()) {
                $output->writeln(sprintf(
                    '... %d converted, %d skipped, %d failed',
                    $totals['done'],
                    $totals['skipped'],
                    $totals['failed']
                ));
            }
        };
        $result = $this->run->execute((float) $budget, $formats, $progress);
        $output->writeln($this->report->summary($result));
        return $result['status'] === 'ok' ? Command::SUCCESS : Command::FAILURE;
    }
}
