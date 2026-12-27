<?php

declare(strict_types=1);

namespace Waffle\Commons\Runtime\Audit;

use Closure;

/**
 * A started audit child process: its handle and its two open output pipes (stdin
 * is already closed). Built by {@see ProcessAuditRunner::startProcess()}, so the
 * runner holds a typed value instead of rediscovering `proc_open()`'s
 * `resource|false` at every use.
 *
 * It owns the read side of the run: {@see self::pump()} streams both pipes as lines
 * until the process ends or a deadline passes, then {@see self::close()} or
 * {@see self::terminate()} releases every resource. It holds no state of its own:
 * the line buffers live in the pump's locals.
 */
final readonly class AuditProcess
{
    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $resources
     */
    public function __construct(
        private array $resources,
    ) {}

    /**
     * Streams stdout and stderr to $onLine, one complete line at a time, until the
     * process has exited and both pipes reached EOF, or until $deadlineNs (an
     * `hrtime(true)` instant) passes. A trailing partial line is flushed either way.
     *
     * @param Closure(string $line, bool $isError): void $onLine
     *
     * @return bool true when the process finished, false when the deadline passed first
     */
    public function pump(Closure $onLine, int $deadlineNs): bool
    {
        $buffers = ['stdout' => '', 'stderr' => ''];
        $finished = false;

        while (!$finished && hrtime(true) < $deadlineNs) {
            $pipes = [$this->resources['stdout'], $this->resources['stderr']];
            $read = $pipes;
            $write = null;
            $except = null;
            if (stream_select($read, $write, $except, 0, ProcessAuditRunner::SELECT_TIMEOUT_US) === false) {
                // A signal interrupted the poll, or it cannot watch these pipes: neither says the process ended.
                // The pipes are non-blocking, so read both after the wait a poll would have made.
                usleep(ProcessAuditRunner::SELECT_TIMEOUT_US);
                $read = $pipes;
            }

            foreach ($read ?? [] as $stream) {
                $key = $stream === $this->resources['stderr'] ? 'stderr' : 'stdout';
                $buffers[$key] = self::frameLines($buffers[$key], $stream, $key === 'stderr', $onLine);
            }

            $finished = !$this->isRunning();
        }

        foreach ($buffers as $key => $rest) {
            if ($rest === '') {
                continue;
            }
            $onLine($rest, $key === 'stderr');
        }

        return $finished;
    }

    /**
     * Closes both pipes and reaps the process.
     *
     * @return int the process exit code
     */
    public function close(): int
    {
        fclose($this->resources['stdout']);
        fclose($this->resources['stderr']);

        return proc_close($this->resources['process']);
    }

    /**
     * Stops a process that is still running, then releases it like {@see self::close()}.
     */
    public function terminate(): void
    {
        proc_terminate($this->resources['process']);
        $this->close();
    }

    private function isRunning(): bool
    {
        $status = proc_get_status($this->resources['process']);

        return $status['running'] === true || !feof($this->resources['stdout']) || !feof($this->resources['stderr']);
    }

    /**
     * Reads one chunk from $stream, emits each complete line of $buffer + chunk via
     * $onLine and returns the trailing partial line for the next read to complete.
     *
     * @param resource $stream
     * @param Closure(string $line, bool $isError): void $onLine
     */
    private static function frameLines(string $buffer, $stream, bool $isError, Closure $onLine): string
    {
        $chunk = fread($stream, ProcessAuditRunner::READ_CHUNK);
        $buffer .= is_string($chunk) ? $chunk : '';
        while (($pos = strpos($buffer, "\n")) !== false) {
            $onLine(rtrim(substr($buffer, 0, $pos), "\r"), $isError);
            $buffer = substr($buffer, $pos + 1);
        }

        return $buffer;
    }
}
