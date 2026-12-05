<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Cores;

/**
 * Counting the machine's cores.
 */
class CoresTest extends TestCase
{
    /**
     * @param string $list the kernel's processor list
     * @return array{int, int} the cores and half of them
     */
    private function cores(string $list): array
    {
        $file = sys_get_temp_dir() . '/rustprism-cpuinfo-' . bin2hex(random_bytes(6));
        file_put_contents($file, $list);
        $cores = new Cores($file);
        $counted = [$cores->count(), $cores->half()];
        unlink($file);
        return $counted;
    }

    public function testCoresAreTheProcessorEntriesAndHalfOfThemAtLeastOne(): void
    {
        $entry = static fn (int $n): string => "processor\t: $n\nmodel name\t: some processor\nflags\t\t: fpu\n\n";

        $this->assertSame([8, 4], $this->cores(implode('', array_map($entry, range(0, 7)))));
        $this->assertSame([3, 1], $this->cores(implode('', array_map($entry, range(0, 2)))));
        $this->assertSame([1, 1], $this->cores($entry(0)));
    }

    public function testAListThatCannotBeReadIsOneCore(): void
    {
        $this->assertSame(1, (new Cores('/nonexistent/cpuinfo'))->count());
        $this->assertSame(1, (new Cores('/nonexistent/cpuinfo'))->half());
        $this->assertSame([1, 1], $this->cores("Features\t: fp asimd\n"));
    }

    public function testThisMachineHasAtLeastOneCore(): void
    {
        $this->assertGreaterThanOrEqual(1, (new Cores())->count());
    }
}
