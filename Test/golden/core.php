<?php
/**
 * Loads the framework's GD image adapter from a fetched copy of the public framework source (never
 * committed here) behind a few stubs, and drives it the way the catalog resize service does.
 *
 * usage: core.php <core-dir> geometry            grid of geometry cases as JSON on stdout
 *                                             (the fixture of the Rust geometry test)
 *        core.php <core-dir> draw <jobs.json>    draws every job; results as JSON on stdout
 */
declare(strict_types=1);

namespace Psr\Log {
    interface LoggerInterface
    {
    }
}

namespace Magento\Framework\App\Filesystem {
    class DirectoryList
    {
        public const ROOT = 'base';
    }
}

namespace Magento\Framework\Exception {
    class FileSystemException extends \Exception
    {
    }
}

namespace Magento\Framework {
    class Phrase
    {
        public function __construct(private string $text, private array $arguments = [])
        {
        }

        public function __toString(): string
        {
            return $this->text;
        }
    }

    class Filesystem
    {
        public function getDirectoryWrite(string $code): object
        {
            return new \stdClass();
        }
    }
}

namespace Magento\Framework\Filesystem\Directory {
    class Write
    {
    }
}

namespace Rustprism\Golden {
    use Magento\Framework\Filesystem;
    use Magento\Framework\Image\Adapter\Gd2;
    use Psr\Log\LoggerInterface;

    $coreDir = $argv[1] ?? '';
    foreach (['AdapterInterface', 'AbstractAdapter', 'Gd2'] as $class) {
        require $coreDir . '/' . $class . '.php';
    }

    /** The core adapter with its protected geometry made readable. */
    class Probe extends Gd2
    {
        public function geometry(int $srcWidth, int $srcHeight, ?int $width, ?int $height): array
        {
            $this->_imageSrcWidth = $srcWidth;
            $this->_imageSrcHeight = $srcHeight;
            return $this->_adaptResizeValues($width, $height);
        }

        public function sourceSize(): array
        {
            return [$this->_imageSrcWidth, $this->_imageSrcHeight];
        }
    }

    function adapter(): Probe
    {
        return new Probe(new Filesystem(), new class implements LoggerInterface {
        });
    }

    function intRect(array $dims): array
    {
        return [
            'dst_x' => (int)$dims['dst']['x'], 'dst_y' => (int)$dims['dst']['y'],
            'dst_width' => (int)$dims['dst']['width'], 'dst_height' => (int)$dims['dst']['height'],
            'frame_width' => (int)$dims['frame']['width'], 'frame_height' => (int)$dims['frame']['height'],
        ];
    }

    function applyRules(Probe $adapter, array $size): void
    {
        $adapter->keepAspectRatio($size['keep_aspect_ratio']);
        $adapter->keepFrame($size['keep_frame']);
        $adapter->keepTransparency($size['keep_transparency']);
        $adapter->constrainOnly($size['constrain_only']);
        $adapter->backgroundColor($size['background']);
        $adapter->quality($size['quality']);
    }

    /**
     * Rows of [source width, source height, width, height, rules, result]. Rules: bit 1 keep aspect ratio,
     * bit 2 keep frame, bit 4 constrain only. Result: [dst x, dst y, dst width, dst height, frame width,
     * frame height], or null where the adapter throws.
     */
    function geometryGrid(): array
    {
        $sources = [
            [2000, 1500], [1500, 2000], [1600, 1600], [3922, 3882], [1700, 2164], [1001, 667], [667, 1001],
            [40, 30], [30, 40], [1, 1], [1, 300], [300, 1], [3, 2], [7, 5], [100, 99], [99, 100], [640, 480],
        ];
        $frames = [
            [240, 300], [300, 240], [265, 265], [700, 700], [1200, 1200], [75, 75], [1, 1], [2, 3], [100, 33],
            [33, 100], [5000, 5000], [2000, 1500], [1999, 1501], [50, null], [null, 50], [333, null], [null, 4000],
        ];
        $out = [];
        foreach ($sources as [$srcWidth, $srcHeight]) {
            foreach ($frames as [$width, $height]) {
                for ($bits = 0; $bits < 8; $bits++) {
                    $adapter = adapter();
                    $adapter->keepAspectRatio((bool)($bits & 1));
                    $adapter->keepFrame((bool)($bits & 2));
                    $adapter->constrainOnly((bool)($bits & 4));
                    try {
                        $rect = array_values(intRect($adapter->geometry($srcWidth, $srcHeight, $width, $height)));
                    } catch (\Throwable $e) {
                        $rect = null;
                    }
                    $out[] = [$srcWidth, $srcHeight, $width, $height, $bits, $rect];
                }
            }
        }
        return $out;
    }

    /** One decode per size, the setters in the service's order, resize, save. */
    function draw(array $jobs): array
    {
        $results = [];
        foreach ($jobs as $job) {
            foreach ($job['sizes'] as $size) {
                $result = ['source' => $job['source'], 'target' => $size['target']];
                try {
                    $adapter = adapter();
                    $adapter->checkDependencies();
                    $adapter->open($job['source']);
                    applyRules($adapter, $size);
                    [$srcWidth, $srcHeight] = $adapter->sourceSize();
                    $rect = intRect($adapter->geometry($srcWidth, $srcHeight, $size['width'], $size['height']));
                    $adapter->resize($size['width'], $size['height']);
                    $adapter->save($size['target']);
                    $results[] = $result + ['status' => 'ok'] + $rect;
                } catch (\Throwable $e) {
                    $results[] = $result + ['status' => 'failed', 'reason' => $e->getMessage()];
                }
            }
        }
        return $results;
    }

    $mode = $argv[2] ?? '';
    if ($mode === 'geometry') {
        echo json_encode(geometryGrid()), "\n";
    } elseif ($mode === 'draw') {
        $jobs = json_decode((string)file_get_contents($argv[3]), true, 16, JSON_THROW_ON_ERROR)['jobs'];
        $start = microtime(true);
        $results = draw($jobs);
        echo json_encode(['seconds' => round(microtime(true) - $start, 3), 'results' => $results]), "\n";
    } else {
        fwrite(STDERR, "usage: core.php <core-dir> geometry | draw <jobs.json>\n");
        exit(2);
    }
}
