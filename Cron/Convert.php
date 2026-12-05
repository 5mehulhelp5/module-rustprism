<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Cron;

use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Model\Copy\Conditions;
use Storeframe\Rustprism\Model\Copy\Run;

/**
 * The background job that makes copies: every five minutes, in a cron group of its own that runs in a
 * separate process, for four minutes at most, so that one run has ended before the next begins.
 *
 * It uses half the processor cores unless a number is set, and the program runs at the lowest
 * priority (Model/Copy/Converter). While the setting is off the job does nothing.
 */
class Convert
{
    /** Seconds a run may work. */
    public const BUDGET = 240.0;

    /**
     * @param Conditions $conditions
     * @param Run $run
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Conditions $conditions,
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
        if (!$this->conditions->enabled()) {
            return;
        }
        $result = $this->run->execute(self::BUDGET);
        if (in_array($result['status'], ['not_ready', 'stopped'], true)) {
            $this->logger->warning('Rustprism: no copies were made: ' . ($result['reason'] ?? $result['status']));
        }
    }
}
