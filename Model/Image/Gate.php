<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Image;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Image;
use Magento\Framework\Image\Adapter\AdapterInterface;
use Magento\Framework\Image\Adapter\ConfigInterface;
use Magento\Framework\Interception\ConfigInterface as InterceptionConfig;
use Storeframe\Rustprism\Model\Readiness;

/**
 * Whether the rustprism program may draw resized pictures in this process.
 *
 * It may when the setting is on, media files are plain files on the local file system, the configured
 * image adapter is GD2, the one whose pictures the program reproduces, no module has a plugin on the
 * image object, and the binary passes its checks (Model/Readiness for the files and the binary). The
 * setting is read first and alone: while it is off nothing else is looked at. What the other checks
 * found is kept for the process; the binary is asked last, because its check costs the most.
 */
class Gate
{
    public const XML_PATH_ENABLED = 'rustprism/resize/enabled';

    /**
     * @var bool whether the checks were done in this process
     */
    private bool $checked = false;

    /**
     * @var string|null what the checks found
     */
    private ?string $checkedProblem = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Readiness $readiness
     * @param ConfigInterface $adapterConfig
     * @param InterceptionConfig $interceptionConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Readiness $readiness,
        private readonly ConfigInterface $adapterConfig,
        private readonly InterceptionConfig $interceptionConfig
    ) {
    }

    /**
     * The setting; off when it cannot be read.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        try {
            return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Null when the configured image adapter is the one the program reproduces; otherwise why not.
     *
     * @return string|null
     */
    public function adapterProblem(): ?string
    {
        $alias = (string) $this->adapterConfig->getAdapterAlias();
        if ($alias !== AdapterInterface::ADAPTER_GD2) {
            return sprintf('the configured image adapter is "%s", not %s', $alias, AdapterInterface::ADAPTER_GD2);
        }
        return null;
    }

    /**
     * Null when no module has a plugin on the image object; otherwise that the framework draws.
     *
     * A plugin on the framework's image object expects the picture to be decoded, drawn and saved
     * inside the call it wraps. The recording image only notes those calls and the file is made later,
     * so such a plugin would run before its file exists. Which module, and on which method, plays no
     * part: the framework's interception configuration is asked whether the type has any plugin at all.
     *
     * @return string|null
     */
    public function imageHookProblem(): ?string
    {
        if ($this->interceptionConfig->hasPlugins(Image::class)) {
            return 'another module has a plugin on the image object';
        }
        return null;
    }

    /**
     * Null when the program may draw once the setting is on; otherwise why the framework draws.
     *
     * Checked once per process.
     *
     * @return string|null
     */
    public function problem(): ?string
    {
        if (!$this->checked) {
            $this->checkedProblem = $this->readiness->storageProblem()
                ?? $this->adapterProblem()
                ?? $this->imageHookProblem()
                ?? $this->readiness->binaryProblem();
            $this->checked = true;
        }
        return $this->checkedProblem;
    }

    /**
     * Whether the program may draw. A check that throws is a no, and is done again the next time.
     *
     * @return bool
     */
    public function ready(): bool
    {
        try {
            return $this->enabled() && $this->problem() === null;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
