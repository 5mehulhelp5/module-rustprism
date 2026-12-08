<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\Image\Adapter\AbstractAdapter;

/**
 * A plugin another module could declare on the image adapter's save(): it keeps what it saw, and its
 * around method asks the adapter's protected destination helper for the path, through a bound closure.
 */
class SavePlugin
{
    /**
     * @var array<int, array{0:string, 1:string|null, 2:string|null}> step, destination, file content then
     */
    public array $events = [];

    /**
     * @var string[] what the adapter's `_prepareDestination()` answered
     */
    public array $prepared = [];

    /**
     * @var \Exception|null thrown by afterSave
     */
    public ?\Exception $afterError = null;

    /**
     * @param AbstractAdapter $subject
     * @param string|null $destination
     * @param string|null $newName
     * @return null
     */
    public function beforeSave(AbstractAdapter $subject, $destination = null, $newName = null)
    {
        $this->events[] = ['before', $destination, $this->content($destination)];
        return null;
    }

    /**
     * @param AbstractAdapter $subject
     * @param callable $proceed
     * @param string|null $destination
     * @param string|null $newName
     * @return mixed
     */
    public function aroundSave(AbstractAdapter $subject, callable $proceed, $destination = null, $newName = null)
    {
        $this->events[] = ['around', $destination, $this->content($destination)];
        $this->prepared[] = \Closure::bind(function () use ($destination, $newName) {
            return $this->_prepareDestination($destination, $newName);
        }, $subject, AbstractAdapter::class)();
        return $proceed($destination, $newName);
    }

    /**
     * @param AbstractAdapter $subject
     * @param mixed $result
     * @param string|null $destination
     * @param string|null $newName
     * @return mixed
     */
    public function afterSave(AbstractAdapter $subject, $result, $destination = null, $newName = null)
    {
        $this->events[] = ['after', $destination, $this->content($destination)];
        if ($this->afterError !== null) {
            throw $this->afterError;
        }
        return $result;
    }

    /**
     * The destinations one step saw, in order.
     *
     * @param string $step 'before', 'around' or 'after'
     * @return string[]
     */
    public function seen(string $step): array
    {
        return array_values(array_map(
            static fn (array $event): ?string => $event[1],
            array_filter($this->events, static fn (array $event): bool => $event[0] === $step)
        ));
    }

    /**
     * @param string|null $file
     * @return string|null
     */
    private function content(?string $file): ?string
    {
        return $file !== null && is_file($file) ? (string) file_get_contents($file) : null;
    }
}
