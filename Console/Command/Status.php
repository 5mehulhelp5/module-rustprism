<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Console\Command;

use Magento\Framework\Image\Adapter\AdapterInterface;
use Magento\Framework\Image\Adapter\ConfigInterface;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Copy\Walker;
use Storeframe\Rustprism\Model\Image\Gate;
use Storeframe\Rustprism\Model\Readiness;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento rustprism:status — the binary check, the settings, the pictures, copies and markers in
 * numbers (counted from the files in one walk of the media directory), the last run and whether resized
 * pictures are drawn by the program, with the configured image adapter named when it is not GD2.
 * Read-only.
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
     * @param Gate $gate
     * @param ConfigInterface $adapterConfig the configured image adapter, only named in the resize line
     */
    public function __construct(
        private readonly Readiness $readiness,
        private readonly Binary $binary,
        private readonly Settings $settings,
        private readonly Walker $walker,
        private readonly Run $run,
        private readonly Gate $gate,
        private readonly ConfigInterface $adapterConfig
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
        $output->writeln('conversion:    ' . $this->conversion($enabled, $problem));
        $output->writeln('page output:   ' . ($this->settings->outputEnabled() ? 'on' : 'off')
            . ' (' . Settings::XML_PATH_OUTPUT_ENABLED . ', as set for the default store)');
        $output->writeln('resize:        ' . $this->resize());
        if ($storageProblem === null) {
            $this->showCounts($output, $formats);
        }
        $last = $this->run->last();
        $output->writeln('last run:      ' . ($last === null
            ? 'none recorded'
            : (string) ($last['time'] ?? '') . ': ' . $this->run->describe($last)));
        return $enabled && $problem !== null ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Whether copies are being made, in words.
     *
     * @param bool $enabled
     * @param string|null $problem why a run would do nothing
     * @return string
     */
    private function conversion(bool $enabled, ?string $problem): string
    {
        if (!$enabled) {
            return 'OFF: no copies are made';
        }
        return $problem !== null
            ? 'NOT READY: ' . $problem
            : 'READY: a background job makes copies every five minutes';
    }

    /**
     * Whether resized pictures are drawn by the program, in words.
     *
     * On a shop set to another image adapter than GD2 the line names it: that adapter draws what the
     * program leaves.
     *
     * @return string
     */
    private function resize(): string
    {
        if (!$this->gate->enabled()) {
            return 'OFF: Magento draws resized pictures (' . Gate::XML_PATH_ENABLED . ')';
        }
        $problem = $this->gate->problem();
        if ($problem !== null) {
            return 'NOT READY: Magento draws resized pictures: ' . $problem;
        }
        $alias = (string) $this->adapterConfig->getAdapterAlias();
        return 'READY: the program draws resized JPEG and PNG pictures'
            . ($alias === AdapterInterface::ADAPTER_GD2
                ? ''
                : '; what it leaves is drawn by the configured adapter (' . $alias . ')');
    }

    /**
     * Writes the pictures and their copies in numbers, from one walk of the media directory.
     *
     * @param OutputInterface $output
     * @param list<string> $formats
     * @return void
     */
    private function showCounts(OutputInterface $output, array $formats): void
    {
        $count = $this->walker->count($formats);
        $output->writeln(sprintf('pictures:      %d (%s)', $count['pictures'], $this->megabytes($count['bytes'])));
        foreach ($count['formats'] as $format => $numbers) {
            $output->writeln(sprintf(
                '%-15s%d copies (%s of originals as %s), %d markers, %d waiting',
                $format . ':',
                $numbers['copies'],
                $this->megabytes($numbers['bytes_in']),
                $this->megabytes($numbers['bytes_out']),
                $numbers['markers'],
                $numbers['waiting']
            ));
        }
    }

    /**
     * A number of bytes in megabytes.
     *
     * @param int $bytes
     * @return string
     */
    private function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, '.', '') . ' MB';
    }
}
