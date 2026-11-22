<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Runtime\Audit;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Runtime\Audit\AuditProcess;
use Waffle\Commons\Runtime\Audit\ProcessAuditRunner;
use Waffle\Commons\Runtime\Exception\ValidationException;
use WaffleTests\Commons\Runtime\AbstractTestCase;

#[CoversClass(ProcessAuditRunner::class)]
#[CoversClass(AuditProcess::class)]
#[CoversClass(ValidationException::class)]
final class ProcessAuditRunnerTest extends AbstractTestCase
{
    public function testStreamsStdoutAndStderrAndReturnsExitCode(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        // scriptPath '-c' + an inline body → `bash -c '<body>'`, exercising the runner
        // without needing a temp script file on disk.
        $exit = new ProcessAuditRunner()->run(
            '-c',
            $this->workingDirectory(),
            ['printf "alpha\nbeta\n"; printf "boom\n" >&2; exit 3'],
            static function (string $line, bool $isError) use (&$lines): void {
                $lines[] = [$line, $isError];
            },
        );

        static::assertSame(3, $exit);
        static::assertContains(['alpha', false], $lines);
        static::assertContains(['beta', false], $lines);
        static::assertContains(['boom', true], $lines);
    }

    public function testTrailingLineWithoutNewlineIsFlushed(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $exit = new ProcessAuditRunner()->run(
            '-c',
            $this->workingDirectory(),
            ['printf "no-newline"'],
            static function (string $line, bool $isError) use (&$lines): void {
                $lines[] = [$line, $isError];
            },
        );

        static::assertSame(0, $exit);
        static::assertContains(['no-newline', false], $lines);
    }

    public function testMissingWorkingDirectoryReportsCannotExecute(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $exit = new ProcessAuditRunner()->run('-c', APP_ROOT . '/var/__igor_no_such_dir__', ['true'], static function (
            string $line,
            bool $isError,
        ) use (&$lines): void {
            $lines[] = [$line, $isError];
        });

        static::assertSame(ProcessAuditRunner::EXIT_CANNOT_EXECUTE, $exit);
        static::assertNotSame([], $lines);
        static::assertTrue($lines[0][1], 'The failure must be reported on the error stream');
    }

    public function testProcessStartFailureReportsCannotExecute(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $exit = new StartFailureRunner()->run('-c', $this->workingDirectory(), ['true'], static function (
            string $line,
            bool $isError,
        ) use (&$lines): void {
            $lines[] = [$line, $isError];
        });

        static::assertSame(ProcessAuditRunner::EXIT_CANNOT_EXECUTE, $exit);
        static::assertNotSame([], $lines);
        static::assertTrue($lines[0][1], 'A start failure must be reported on the error stream');
    }

    public function testTypedStartSeamReturningNullReportsCannotExecute(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $exit = new TypedStartFailureRunner()->run('-c', $this->workingDirectory(), ['true'], static function (
            string $line,
            bool $isError,
        ) use (&$lines): void {
            $lines[] = [$line, $isError];
        });

        static::assertSame(ProcessAuditRunner::EXIT_CANNOT_EXECUTE, $exit);
        static::assertNotSame([], $lines);
        static::assertTrue($lines[0][1], 'A start failure must be reported on the error stream');
    }

    public function testAPartialStartReleasesWhatWasOpenedAndReportsCannotExecute(): void
    {
        $noop = static function (string $line, bool $isError): void {};

        $orphanPipes = new OrphanPipesRunner();
        static::assertSame(ProcessAuditRunner::EXIT_CANNOT_EXECUTE, $orphanPipes->run(
            '-c',
            $this->workingDirectory(),
            ['true'],
            $noop,
        ));
        static::assertNotNull($orphanPipes->pipe);
        static::assertFalse(is_resource($orphanPipes->pipe->value), 'An opened pipe must be closed');

        static::assertSame(ProcessAuditRunner::EXIT_CANNOT_EXECUTE, new MissingStderrRunner()->run(
            '-c',
            $this->workingDirectory(),
            ['true'],
            $noop,
        ));
    }

    public function testAProcessPastItsDeadlineIsStoppedAndReportsTimedOut(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $started = hrtime(true);
        $exit = new ProcessAuditRunner(timeoutSeconds: 1)->run(
            '-c',
            $this->workingDirectory(),
            ['printf "started\n"; exec sleep 30'],
            static function (string $line, bool $isError) use (&$lines): void {
                $lines[] = [$line, $isError];
            },
        );
        $elapsedSeconds = (hrtime(true) - $started) / 1_000_000_000;

        static::assertSame(ProcessAuditRunner::EXIT_TIMED_OUT, $exit);
        static::assertLessThan(10, $elapsedSeconds, 'The deadline must stop the process long before it ends');
        static::assertContains(['started', false], $lines, 'Output read before the deadline is still streamed');
        static::assertNotSame([], $lines);
        $last = $lines[count($lines) - 1];
        static::assertTrue($last[1], 'The timeout must be reported on the error stream');
        static::assertStringContainsString('deadline', $last[0]);
    }

    public function testANonPositiveTimeoutIsRefused(): void
    {
        try {
            new ProcessAuditRunner(timeoutSeconds: 0);
            static::fail('A zero timeout must be refused.');
        } catch (ValidationException $refused) {
            static::assertSame('timeoutSeconds', $refused->getField());
        }
    }

    public function testCarriageReturnLineEndingsAreStripped(): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $exit = new ProcessAuditRunner()->run(
            '-c',
            $this->workingDirectory(),
            ['printf "one\r\ntwo\n" >&2'],
            static function (string $line, bool $isError) use (&$lines): void {
                $lines[] = [$line, $isError];
            },
        );

        static::assertSame(0, $exit);
        static::assertSame([['one', true], ['two', true]], $lines);
    }

    private function workingDirectory(): string
    {
        $dir = APP_ROOT . '/var';

        return is_dir($dir) ? $dir : APP_ROOT;
    }
}

/**
 * Test double that forces the {@see ProcessAuditRunner::openProcess()} seam to
 * fail, exercising the "cannot start" branch deterministically.
 */
final readonly class StartFailureRunner extends ProcessAuditRunner
{
    #[\Override]
    protected function openProcess(array $command, array $descriptors, array &$pipes, string $workingDirectory)
    {
        return false;
    }
}

/**
 * Test double for the typed {@see ProcessAuditRunner::startProcess()} seam.
 */
final readonly class TypedStartFailureRunner extends ProcessAuditRunner
{
    #[\Override]
    protected function startProcess(array $command, string $workingDirectory): ?AuditProcess
    {
        return null;
    }
}

/**
 * Holds the pipe a {@see OrphanPipesRunner} handed out, for the closed-check.
 */
final class PipeBox
{
    /** @var resource|null */
    public $value = null;
}

/**
 * Test double whose `proc_open` seam opens a pipe yet reports failure.
 */
final readonly class OrphanPipesRunner extends ProcessAuditRunner
{
    public PipeBox $pipe;

    public function __construct()
    {
        parent::__construct();
        $this->pipe = new PipeBox();
    }

    #[\Override]
    protected function openProcess(array $command, array $descriptors, array &$pipes, string $workingDirectory)
    {
        $stream = fopen('php://memory', 'r');
        if (is_resource($stream)) {
            $pipes = [1 => $stream];
            $this->pipe->value = $stream;
        }

        return false;
    }
}

/**
 * Test double whose process starts without a stderr pipe.
 */
final readonly class MissingStderrRunner extends ProcessAuditRunner
{
    #[\Override]
    protected function openProcess(array $command, array $descriptors, array &$pipes, string $workingDirectory)
    {
        unset($descriptors[2]);

        return parent::openProcess($command, $descriptors, $pipes, $workingDirectory);
    }
}
