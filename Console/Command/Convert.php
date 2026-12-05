<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Console\Command;

use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento rustprism:convert — makes the copies that are missing, as the background job does.
 *
 * Without options it walks the whole media directory until it is through. `--path` keeps it to one
 * folder or one file, `--budget` ends the run after that many seconds, `--format` makes one format,
 * also one that is not among the configured ones. Exit code 0 when the run worked, 1 when it could
 * not (switched off, a failed condition, another run at work, an option that makes no sense).
 */
class Convert extends Command
{
    private const OPTION_PATH = 'path';
    private const OPTION_BUDGET = 'budget';
    private const OPTION_FORMAT = 'format';

    /**
     * @param Run $run
     */
    public function __construct(private readonly Run $run)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('rustprism:convert')
            ->setDescription('Make the AVIF and WebP copies of media pictures that are missing')
            ->addOption(
                self::OPTION_PATH,
                null,
                InputOption::VALUE_REQUIRED,
                'Only this folder or file under the media directory'
            )
            ->addOption(
                self::OPTION_BUDGET,
                null,
                InputOption::VALUE_REQUIRED,
                'Seconds to work; 0 for until the walk is through',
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
        try {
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
            $path = $input->getOption(self::OPTION_PATH);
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
            $result = $this->run->execute(
                (float) $budget,
                $format === null ? null : [(string) $format],
                $path === null ? null : (string) $path,
                $progress
            );
            $output->writeln($this->run->describe($result));
            return $result['status'] === 'ok' ? Command::SUCCESS : Command::FAILURE;
        } catch (\Throwable $e) {
            $output->writeln('rustprism:convert could not run: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
