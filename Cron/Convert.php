<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Cron;

use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * The background job that makes copies: every five minutes, in a cron group of its own that runs in a
 * separate process, with a budget of four minutes. A run can go on past its budget, seven and a half
 * minutes in all at the very latest (Model/Copy/Run); the lock of a run makes a job that begins
 * meanwhile end at once, so two runs never work at the same time.
 *
 * It uses half the processor cores, and the program runs at the lowest priority
 * (Model/Copy/Converter). While the setting is off the job does nothing.
 */
class Convert
{
    /**
     * @param Settings $settings
     * @param Run $run
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Run $run,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Runs the job.
     *
     * @return void
     */
    public function execute(): void
    {
        if (!$this->settings->enabled()) {
            return;
        }
        try {
            $result = $this->run->execute(Settings::BUDGET);
        } catch (\Throwable $e) {
            $result = ['status' => 'stopped', 'reason' => $e->getMessage()];
        }
        if (in_array($result['status'], ['not_ready', 'stopped'], true)) {
            $this->logger->warning('Rustprism: no copies were made: ' . ($result['reason'] ?? $result['status']));
        }
    }
}
