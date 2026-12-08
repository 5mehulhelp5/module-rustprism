<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Etc;

use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Every constructor argument of the module's classes can be built by the object manager.
 *
 * An argument typed with an interface or an abstract class needs a preference (in the application's
 * own configuration or in a module's global one) or an argument of its own in this module's di.xml.
 * Unit tests hand every class its collaborators themselves, so only this test notices an interface
 * nobody has a preference for.
 */
class ConstructorWiringTest extends TestCase
{
    private const FOLDERS = ['Console', 'Cron', 'Model', 'Plugin'];

    /** What the object manager hands out without a preference: itself. */
    private const ALWAYS_THERE = [ObjectManagerInterface::class => true];

    private function module(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The folder of the application the module is installed in, or null.
     */
    private function application(): ?string
    {
        $folder = $this->module();
        for ($up = 0; $up < 6; $up++) {
            $folder = dirname($folder);
            if (is_file($folder . '/app/etc/di.xml')) {
                return $folder;
            }
        }
        return null;
    }

    /**
     * @return array<string, true> the types that have a preference outside an area
     */
    private function preferences(string $application): array
    {
        $files = array_merge(
            [$application . '/app/etc/di.xml', $this->module() . '/etc/di.xml'],
            glob($application . '/vendor/*/*/etc/di.xml') ?: []
        );
        $preferences = [];
        foreach ($files as $file) {
            $xml = simplexml_load_string((string) file_get_contents($file));
            $this->assertNotFalse($xml, $file);
            foreach ($xml->preference as $preference) {
                $preferences[ltrim((string) $preference['for'], '\\')] = true;
            }
        }
        return $preferences;
    }

    /**
     * @return array<string, true> "class::argument" for every argument this module's di.xml files set
     */
    private function arguments(): array
    {
        $arguments = [];
        $files = array_merge([$this->module() . '/etc/di.xml'], glob($this->module() . '/etc/*/di.xml') ?: []);
        foreach ($files as $file) {
            $xml = simplexml_load_string((string) file_get_contents($file));
            $this->assertNotFalse($xml, $file);
            foreach ($xml->type as $type) {
                foreach ($type->arguments->argument ?? [] as $argument) {
                    $arguments[ltrim((string) $type['name'], '\\') . '::' . $argument['name']] = true;
                }
            }
        }
        return $arguments;
    }

    /**
     * @return list<class-string>
     */
    private function classes(): array
    {
        $classes = [];
        foreach (self::FOLDERS as $folder) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->module() . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($this->module()) + 1, -4);
                $classes[] = 'Storeframe\\Rustprism\\' . str_replace('/', '\\', $relative);
            }
        }
        sort($classes);
        return $classes;
    }

    /**
     * One pass over every argument of every constructor, with a reason for each one that is let through.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function testEveryConstructorArgumentCanBeBuilt(): void
    {
        $application = $this->application();
        if ($application === null) {
            $this->markTestSkipped('the module is not inside an application with app/etc/di.xml');
        }
        $preferences = $this->preferences($application) + self::ALWAYS_THERE;
        $arguments = $this->arguments();
        $classes = $this->classes();
        $this->assertGreaterThan(15, count($classes));
        $unbuildable = [];
        $checked = 0;

        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            if ($reflection->isInterface() || $reflection->isAbstract() || $constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || $parameter->isOptional()
                    || isset($arguments[$class . '::' . $parameter->getName()])) {
                    continue;
                }
                $checked++;
                $wanted = new \ReflectionClass($type->getName());
                if (($wanted->isInterface() || $wanted->isAbstract()) && !isset($preferences[$wanted->getName()])) {
                    $unbuildable[] = $class . '::$' . $parameter->getName() . ' (' . $wanted->getName() . ')';
                }
            }
        }

        $this->assertGreaterThan(25, $checked);
        $this->assertSame([], $unbuildable, 'no preference and no argument in di.xml');
    }

    public function testEveryClassTheDiFilesNameExistsAndFitsTheArgumentItIsGivenTo(): void
    {
        $checked = 0;
        $files = array_merge([$this->module() . '/etc/di.xml'], glob($this->module() . '/etc/*/di.xml') ?: []);
        foreach ($files as $file) {
            $xml = simplexml_load_string((string) file_get_contents($file));
            $this->assertNotFalse($xml, $file);
            foreach ($xml->xpath('//plugin') as $plugin) {
                $this->assertTrue(class_exists((string) $plugin['type']), (string) $plugin['type']);
                $checked++;
            }
            foreach ($xml->type as $type) {
                $constructor = (new \ReflectionClass((string) $type['name']))->getConstructor();
                if ($constructor === null) {
                    // an interface: its arguments go to whatever class the application prefers for it
                    continue;
                }
                $wanted = [];
                foreach ($constructor->getParameters() as $parameter) {
                    $wanted[$parameter->getName()] = (string) $parameter->getType();
                }
                foreach ($type->arguments->argument ?? [] as $argument) {
                    $name = (string) $argument['name'];
                    $this->assertArrayHasKey($name, $wanted, $type['name'] . ' has no argument ' . $name);
                    if ((string) $argument->attributes('xsi', true)['type'] !== 'object') {
                        continue;
                    }
                    // a proxy is generated by the application; it stands for the class it is named after
                    $class = preg_replace('/\\\\Proxy$/', '', trim((string) $argument));
                    $this->assertTrue(class_exists($class), $class);
                    $this->assertTrue(is_a($class, ltrim($wanted[$name], '?'), true), $class . ' as ' . $wanted[$name]);
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(7, $checked);
    }
}
