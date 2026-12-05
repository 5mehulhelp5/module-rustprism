<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Model\Readiness;

/**
 * Whether copies can be made in this process.
 *
 * They can when the setting is on, at least one format is chosen, media files are plain files on the
 * local file system and the binary passes its checks.
 */
class Conditions
{
    /**
     * @param Settings $settings
     * @param Readiness $readiness
     */
    public function __construct(private readonly Settings $settings, private readonly Readiness $readiness)
    {
    }

    /**
     * The setting.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->settings->enabled();
    }

    /**
     * The formats that are made.
     *
     * @return list<string>
     */
    public function formats(): array
    {
        return $this->settings->formats();
    }

    /**
     * Null when copies can be made; otherwise why not.
     *
     * @return string|null
     */
    public function problem(): ?string
    {
        if (!$this->settings->enabled()) {
            return 'making copies is switched off';
        }
        if ($this->settings->formats() === []) {
            return 'no format is chosen';
        }
        return $this->readiness->storageProblem() ?? $this->readiness->binaryProblem();
    }
}
