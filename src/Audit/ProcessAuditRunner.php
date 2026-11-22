<?php

declare(strict_types=1);

namespace Waffle\Commons\Runtime\Audit;

use Closure;
use Waffle\Commons\Contracts\Runtime\AuditRunnerInterface;
use Waffle\Commons\Runtime\Exception\ValidationException;

/**
 * {@see AuditRunnerInterface} adapter backed by `proc_open`.
 *
 * The script is executed WITHOUT a shell (argv array form), so there is no
 * string interpolation / injection surface and none of the lint-banned
 * `exec`/`system`/`shell_exec`/`passthru` helpers are touched. Stdout and stderr
 * are read non-blocking and split into lines, so a long audit streams to the
 * caller as it runs instead of buffering until completion. A run that outlives
 * its deadline is stopped and reports {@see self::EXIT_TIMED_OUT}.
 *
 * The run is three steps: {@see self::startProcess()} spawns the child and returns
 * a typed {@see AuditProcess} (or null), {@see AuditProcess::pump()} streams its
 * output as lines until it ends or the deadline passes, then the process is reaped.
 *
 * Not `final` only so tests can override the {@see self::startProcess()} and
 * {@see self::openProcess()} seams and exercise the start-failure path; it carries
 * no other extension point.
 */
readonly class ProcessAuditRunner implements AuditRunnerInterface
{
    /** Bytes pulled from each pipe per read. */
    public const int READ_CHUNK = 8192;

    /** Idle poll budget for stream_select, in microseconds. */
    public const int SELECT_TIMEOUT_US = 200_000;

    /** Exit code reported when the process cannot be started at all. */
    public const int EXIT_CANNOT_EXECUTE = 127;

    /** Exit code reported when the process outlived its deadline and was stopped. */
    public const int EXIT_TIMED_OUT = 124;

    /** Default deadline of one audit run, in seconds. */
    public const int DEFAULT_TIMEOUT_SECONDS = 900;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    public function __construct(
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if ($timeoutSeconds < 1) {
            throw new ValidationException('The audit timeout must be at least one second.', 'timeoutSeconds');
        }
    }

    #[\Override]
    public function run(string $scriptPath, string $workingDirectory, array $arguments, Closure $onLine): int
    {
        $command = new IgorAuditConfig($scriptPath, $arguments)->toCommand();

        if (!is_dir($workingDirectory)) {
            $onLine(sprintf('Audit working directory does not exist: %s', $workingDirectory), true);

            return self::EXIT_CANNOT_EXECUTE;
        }

        $process = $this->startProcess($command, $workingDirectory);
        if ($process === null) {
            $onLine(sprintf('Unable to start audit process: %s', implode(' ', $command)), true);

            return self::EXIT_CANNOT_EXECUTE;
        }

        $deadlineNs = hrtime(true) + ($this->timeoutSeconds * self::NANOSECONDS_PER_SECOND);
        if ($process->pump($onLine, $deadlineNs)) {
            return $process->close();
        }

        $process->terminate();
        $onLine(sprintf('Audit process exceeded its %d s deadline and was stopped.', $this->timeoutSeconds), true);

        return self::EXIT_TIMED_OUT;
    }

    /**
     * Spawns the audit process with stdin closed and both output pipes
     * non-blocking. Returns null, with every opened resource released, when the
     * process or one of its pipes could not be opened.
     *
     * @param list<string> $command
     */
    protected function startProcess(array $command, string $workingDirectory): ?AuditProcess
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $handle = $this->openProcess($command, $descriptors, $pipes, $workingDirectory);
        // `?? null` + is_resource narrows each pipe to a resource for strict array-index analysis.
        $stdin = $pipes[0] ?? null;
        $stdout = $pipes[1] ?? null;
        $stderr = $pipes[2] ?? null;
        if (!is_resource($handle) || !is_resource($stdin) || !is_resource($stdout) || !is_resource($stderr)) {
            foreach ($pipes as $pipe) {
                if (!is_resource($pipe)) {
                    continue;
                }
                fclose($pipe);
            }
            if (is_resource($handle)) {
                proc_close($handle);
            }

            return null;
        }

        fclose($stdin);
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);

        return new AuditProcess(['process' => $handle, 'stdout' => $stdout, 'stderr' => $stderr]);
    }

    /**
     * Seam over native `proc_open` so the start-failure branch is testable.
     * {@see self::startProcess()} is the typed seam; this one keeps its signature
     * for existing overrides until the 1.0 API allows a typed return.
     *
     * @param list<string> $command
     * @param array<int, array{0: string, 1: string}> $descriptors
     * @param array<int, resource> $pipes Populated by reference with the child's stdio pipes.
     *
     * @return resource|false
     */
    protected function openProcess(array $command, array $descriptors, array &$pipes, string $workingDirectory)
    {
        return proc_open($command, $descriptors, $pipes, $workingDirectory);
    }
}
