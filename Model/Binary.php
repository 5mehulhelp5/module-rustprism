<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\Component\ComponentRegistrar;

/**
 * The rustprism binaries shipped inside this module: bin/rustprism-x86_64 and bin/rustprism-aarch64, builds
 * of the same source against glibc (2.34 or newer on the host), each with its own .sha256. The host's
 * architecture picks one. The module accepts exactly the version it ships with, and only when the chosen
 * file's sha256 equals its pin. Any problem is reported as text and the caller does nothing.
 *
 * The pin shows a damaged file or a build that does not belong to this module release. It is no
 * protection against someone who can write the module's folder: that someone can write the pin too.
 *
 * The check (the hash and a start of the program for its version) is done once per process, the first
 * time it is needed.
 */
class Binary
{
    /** `rustprism --version` output this module release accepts. */
    public const ACCEPTED_VERSION = 'rustprism 0.2.0';

    /** Seconds the program may take to print its version. */
    private const VERSION_LIMIT = 5.0;

    /**
     * Seconds a list of copies may take when the caller names no limit: a base and a part per copy.
     * An AVIF of a very large original takes minutes on one thread.
     */
    private const CONVERT_LIMIT = 120.0;
    private const CONVERT_LIMIT_PER_COPY = 60.0;

    /**
     * An original with more pixels than this is refused by the program, so that one huge upload cannot
     * use up the memory of a small server.
     */
    public const MAX_SOURCE_PIXELS = 25_000_000;

    /** Where the system's `nice` is looked for; it starts the program with the lowest priority. */
    private const NICE_FILES = ['/usr/bin/nice', '/bin/nice'];

    /**
     * @var string
     */
    private readonly string $machine;

    /**
     * @var bool whether the check was done in this process
     */
    private bool $checked = false;

    /**
     * @var string|null what the check found
     */
    private ?string $checkedProblem = null;

    /**
     * @param ComponentRegistrar $componentRegistrar
     * @param string|null $machine `php_uname('m')` of the host; a value is for tests
     * @param list<string>|null $niceFiles where `nice` is looked for instead of the usual places; for tests
     */
    public function __construct(
        private readonly ComponentRegistrar $componentRegistrar,
        ?string $machine = null,
        private readonly ?array $niceFiles = null
    ) {
        $this->machine = $machine ?? php_uname('m');
    }

    /**
     * The shipped build for this host.
     *
     * 'x86_64' (x86_64, amd64) or 'aarch64' (aarch64, arm64); null for any other architecture.
     *
     * @return string|null
     */
    public function architecture(): ?string
    {
        return match (strtolower($this->machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };
    }

    /**
     * Path of the shipped binary for this host's architecture.
     *
     * @return string
     */
    public function path(): string
    {
        return $this->componentRegistrar->getPath(ComponentRegistrar::MODULE, 'Storeframe_Rustprism')
            . '/bin/rustprism-' . ($this->architecture() ?? 'unsupported');
    }

    /**
     * Null when the binary is usable; otherwise why not. Checked once per process.
     *
     * @return string|null
     */
    public function problem(): ?string
    {
        if (!$this->checked) {
            $this->checkedProblem = $this->startProblem() ?? $this->fullCheck();
            $this->checked = true;
        }
        return $this->checkedProblem;
    }

    /**
     * The hash against the pin and the program's own version; null when both are right.
     *
     * @return string|null
     */
    private function fullCheck(): ?string
    {
        $problem = $this->fileProblem();
        if ($problem !== null) {
            return $problem;
        }
        $version = $this->askVersion();
        if ($version !== self::ACCEPTED_VERSION) {
            return sprintf('binary version "%s" is not the accepted "%s"', (string) $version, self::ACCEPTED_VERSION);
        }
        return null;
    }

    /**
     * Null when this PHP can start a program; otherwise why not.
     *
     * @return string|null
     */
    private function startProblem(): ?string
    {
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function) || in_array($function, $disabled, true)) {
                return 'PHP cannot start a program: ' . $function . ' is disabled';
            }
        }
        return null;
    }

    /**
     * Null when there is a build for this host and it is an executable file; otherwise why not.
     *
     * @return string|null
     */
    private function presenceProblem(): ?string
    {
        if ($this->architecture() === null) {
            return sprintf('no rustprism build for architecture "%s" (supported: x86_64, aarch64)', $this->machine);
        }
        $bin = $this->path();
        clearstatcache(true, $bin);
        if (!is_file($bin)) {
            return 'binary missing: ' . $bin;
        }
        if (!is_executable($bin)) {
            return 'binary not executable: ' . $bin;
        }
        return null;
    }

    /**
     * Null when the file may be run: it is there, executable and equal to its sha256 pin; otherwise why not.
     *
     * @return string|null
     */
    private function fileProblem(): ?string
    {
        $problem = $this->presenceProblem();
        if ($problem !== null) {
            return $problem;
        }
        $arch = (string) $this->architecture();
        $bin = $this->path();
        $pinFile = $bin . '.sha256';
        clearstatcache(true, $pinFile);
        $pin = is_file($pinFile) ? strtolower(trim((string) strtok((string) file_get_contents($pinFile), " \n"))) : '';
        if (!preg_match('/^[0-9a-f]{64}$/', $pin)) {
            return sprintf('bin/rustprism-%s.sha256 missing or invalid', $arch);
        }
        $actual = hash_file('sha256', $bin);
        if (!is_string($actual) || !hash_equals($pin, $actual)) {
            return sprintf('binary sha256 differs from bin/rustprism-%s.sha256', $arch);
        }
        return null;
    }

    /**
     * The `rustprism --version` output of the binary; null when the file may not be run (no build fits,
     * it is missing, not executable or differs from its pin) or it fails.
     *
     * @return string|null
     */
    public function version(): ?string
    {
        return ($this->startProblem() ?? $this->fileProblem()) === null ? $this->askVersion() : null;
    }

    /**
     * Runs the binary for its version; the caller has checked the file.
     *
     * @return string|null
     */
    private function askVersion(): ?string
    {
        $r = $this->run(['--version'], self::VERSION_LIMIT);
        return $r['exit'] === 0 ? trim($r['stdout']) : null;
    }

    /**
     * Seconds a list of that many copies may take when the caller names no limit.
     *
     * @param int $copies
     * @return float
     */
    public function convertLimit(int $copies): float
    {
        return self::CONVERT_LIMIT + self::CONVERT_LIMIT_PER_COPY * $copies;
    }

    /**
     * Hands a list of copies to the binary's `convert` mode (no shell) and returns what it answered.
     *
     * $jobs is the program's job list for copies: one entry per copy with `source`, `target`, `format`
     * and its options. $threads 0 lets the program use every core. $limit is the seconds the list may
     * take; null for convertLimit(). With $lowPriority the program is started through the system's
     * `nice` at the lowest priority when that is installed, and as usual when it is not: `nice`
     * replaces itself with the program, so the process that is watched and stopped is the program.
     * `started` says whether the program was started at all: when it is false, nothing was tried and
     * `stderr` holds why. A binary with a problem (problem()) is not run. The program gets the cap on
     * the pixels of an original (MAX_SOURCE_PIXELS).
     *
     * @param array $jobs
     * @param int $threads
     * @param float|null $limit
     * @param bool $lowPriority
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool}
     */
    public function convert(array $jobs, int $threads = 0, ?float $limit = null, bool $lowPriority = false): array
    {
        $notStarted = static fn (string $why): array => ['exit' => -1, 'stdout' => '', 'stderr' => $why,
            'seconds' => 0.0, 'started' => false];
        $problem = $this->problem();
        if ($problem !== null) {
            return $notStarted($problem);
        }
        $input = json_encode(['jobs' => array_values($jobs)], JSON_UNESCAPED_SLASHES);
        if (!is_string($input)) {
            return $notStarted('the job list cannot be written as JSON: ' . json_last_error_msg());
        }
        $args = ['convert', '--max-source-pixels', (string) self::MAX_SOURCE_PIXELS];
        if ($threads > 0) {
            array_push($args, '--threads', (string) $threads);
        }
        return $this->run($args, $limit ?? $this->convertLimit(count($jobs)), $input, $this->nice($lowPriority));
    }

    /**
     * What is put in front of the program to start it with the lowest priority.
     *
     * Nothing when that is not wanted or the system has no `nice`.
     *
     * @param bool $lowPriority
     * @return list<string>
     */
    private function nice(bool $lowPriority): array
    {
        foreach ($lowPriority ? ($this->niceFiles ?? self::NICE_FILES) : [] as $file) {
            if (is_file($file) && is_executable($file)) {
                return [$file, '-n', '19'];
            }
        }
        return [];
    }

    /**
     * Runs the binary with the given arguments (no shell) and collects its output.
     *
     * The input, when given, is put in an unnamed temporary file that becomes the program's standard
     * input, so a program that never reads cannot block this process. Nothing is thrown from here:
     * whatever goes wrong is an answer with exit -1 and the reason.
     *
     * @param list<string> $args
     * @param float $timeout
     * @param string|null $input
     * @param list<string> $starter a program and its arguments that start the binary in their place
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool}
     */
    private function run(array $args, float $timeout, ?string $input = null, array $starter = []): array
    {
        $failed = static fn (string $why): array => ['exit' => -1, 'stdout' => '', 'stderr' => $why, 'seconds' => 0.0,
            'started' => false];
        $problem = $this->startProblem();
        if ($problem !== null) {
            return $failed($problem);
        }
        try {
            return $this->start($args, $timeout, $input, $starter);
        } catch (\Throwable $e) {
            return $failed('the program could not be run: ' . $e->getMessage());
        }
    }

    /**
     * Starts the binary and waits for it; see run().
     *
     * @param list<string> $args
     * @param float $timeout
     * @param string|null $input
     * @param list<string> $starter
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool}
     */
    private function start(array $args, float $timeout, ?string $input, array $starter = []): array
    {
        $start = microtime(true);
        $failed = static fn (string $why): array => ['exit' => -1, 'stdout' => '', 'stderr' => $why, 'seconds' => 0.0,
            'started' => false];
        if (!is_file($this->path())) {
            return $failed('binary missing: ' . $this->path());
        }
        $stdin = ['file', '/dev/null', 'r'];
        if ($input !== null) {
            $stdin = tmpfile();
            if ($stdin === false || fwrite($stdin, $input) !== strlen($input) || !rewind($stdin)) {
                return $failed('job list could not be handed over');
            }
        }
        $spec = [0 => $stdin, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // phpcs:ignore Magento2.Security.InsecureFunction -- the module's own pinned binary, argument list, no shell
        $proc = proc_open([...$starter, $this->path(), ...$args], $spec, $pipes);
        if (!is_resource($proc)) {
            return $failed('proc_open failed');
        }
        $out = '';
        $err = '';
        $exit = -1;
        try {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            while (true) {
                $read = [$pipes[1], $pipes[2]];
                $w = null;
                $e = null;
                $wait = max(0.0, min(1.0, $timeout - (microtime(true) - $start)));
                // phpcs:ignore Generic.PHP.NoSilencedErrors -- a signal may interrupt the wait; false is handled
                if (@stream_select($read, $w, $e, (int) $wait, (int) (($wait - (int) $wait) * 1e6)) !== false) {
                    foreach ($read as $p) {
                        $chunk = (string) fread($p, 65536);
                        if ($p === $pipes[1]) {
                            $out .= $chunk;
                        } else {
                            $err .= $chunk;
                        }
                    }
                }
                // phpcs:ignore Magento2.Security.InsecureFunction -- status of the process started above
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $exit = (int) $status['exitcode'];
                    $out .= (string) stream_get_contents($pipes[1]);
                    $err .= (string) stream_get_contents($pipes[2]);
                    break;
                }
                if (microtime(true) - $start >= $timeout) {
                    // phpcs:ignore Magento2.Security.InsecureFunction -- stops the process above after its time limit
                    proc_terminate($proc, 9);
                    $err = trim($err . "\nstopped after " . round($timeout, 1) . ' s');
                    break;
                }
            }
        } finally {
            // phpcs:ignore Magento2.Security.InsecureFunction -- status of the process started above
            if (proc_get_status($proc)['running']) {
                // left early (an error): stop it, or proc_close() would wait for it
                // phpcs:ignore Magento2.Security.InsecureFunction -- stops the process started above
                proc_terminate($proc, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            // phpcs:ignore Magento2.Security.InsecureFunction -- releases the process started above
            proc_close($proc);
        }
        return ['exit' => $exit, 'stdout' => $out, 'stderr' => $err, 'seconds' => microtime(true) - $start,
            'started' => true];
    }
}
