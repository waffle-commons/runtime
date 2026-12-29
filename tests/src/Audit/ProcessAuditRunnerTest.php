<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Runtime\Audit;

use phpmock\phpunit\PHPMock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use Waffle\Commons\Runtime\Audit\AuditProcess;
use Waffle\Commons\Runtime\Audit\ProcessAuditRunner;
use Waffle\Commons\Utils\Exception\ValidationException;
use WaffleTests\Commons\Runtime\AbstractTestCase;

#[CoversClass(ProcessAuditRunner::class)]
#[CoversClass(AuditProcess::class)]
final class ProcessAuditRunnerTest extends AbstractTestCase
{
    use PHPMock;

    private const string AUDIT_NAMESPACE = 'Waffle\\Commons\\Runtime\\Audit';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Defined before the first run resolves the native function, or the mock is never called.
        self::defineFunctionMock(self::AUDIT_NAMESPACE, 'stream_select');
    }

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

    /**
     * A script may catch the stop signal and go on: the deadline is a bound all the same. The second script is shaped
     * like igor.sh, whose shell only handles the signal once the program it waits for has ended.
     */
    #[TestWith(['trap "" TERM; printf "started\n"; sleep 12; true'], 'ignores the signal')]
    #[TestWith(['trap "true" TERM; printf "started\n"; sleep 12; true'], 'handles it once its own child ends')]
    public function testAProcessThatOutlivesTheStopSignalIsKilled(string $script): void
    {
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $started = hrtime(true);
        $exit = new ProcessAuditRunner(timeoutSeconds: 1)->run(
            '-c',
            $this->workingDirectory(),
            [$script],
            static function (string $line, bool $isError) use (&$lines): void {
                $lines[] = [$line, $isError];
            },
        );
        $elapsedSeconds = (hrtime(true) - $started) / 1_000_000_000;

        static::assertSame(ProcessAuditRunner::EXIT_TIMED_OUT, $exit);
        static::assertLessThan(6, $elapsedSeconds, 'The run must end soon after its deadline, not with the script');
        static::assertContains(['started', false], $lines);
    }

    /** A poll that fails (a signal interrupted it) says nothing about the process: its output and exit code still come. */
    public function testAFailedPollDoesNotEndTheRun(): void
    {
        $this
            ->getFunctionMock(self::AUDIT_NAMESPACE, 'stream_select')
            ->expects($this->atLeastOnce())
            ->willReturn(false);
        /** @var list<array{0: string, 1: bool}> $lines */
        $lines = [];

        $exit = new ProcessAuditRunner(timeoutSeconds: 10)->run(
            '-c',
            $this->workingDirectory(),
            ['printf "early\n"; sleep 0.3; printf "late\n" >&2; exit 3'],
            static function (string $line, bool $isError) use (&$lines): void {
                $lines[] = [$line, $isError];
            },
        );

        static::assertSame([['early', false], ['late', true]], $lines);
        static::assertSame(3, $exit);
    }

    public function testTheDeadlineHoldsWhenThePollFails(): void
    {
        $this
            ->getFunctionMock(self::AUDIT_NAMESPACE, 'stream_select')
            ->expects($this->atLeastOnce())
            ->willReturn(false);
        $noop = static function (string $line, bool $isError): void {};

        $exit = new ProcessAuditRunner(timeoutSeconds: 1)->run(
            '-c',
            $this->workingDirectory(),
            ['exec sleep 4'],
            $noop,
        );

        static::assertSame(ProcessAuditRunner::EXIT_TIMED_OUT, $exit);
    }

    /**
     * @deprecated since 0.1.0-beta8: tests the deprecated ProcessAuditRunner::openProcess() (B15); removed with it in 1.0.0-RC1
     */
    #[IgnoreDeprecations]
    public function testTheDeprecatedProcessSeamStillOpensAProcess(): void
    {
        $this->expectUserDeprecationMessageMatches('/openProcess\(\) is deprecated since 0\.1\.0-beta8/');

        static::assertSame(3, new FormerSeamRunner()->exitCodeOf(['bash', '-c', 'exit 3'], $this->workingDirectory()));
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
 * A subclass that calls the former {@see ProcessAuditRunner::openProcess()} seam.
 *
 * @deprecated since 0.1.0-beta8: goes through the deprecated openProcess() (B15); removed with it in 1.0.0-RC1
 */
final readonly class FormerSeamRunner extends ProcessAuditRunner
{
    /** @param list<string> $command */
    public function exitCodeOf(array $command, string $workingDirectory): int
    {
        $pipes = [];
        $process = $this->openProcess($command, [], $pipes, $workingDirectory);

        return is_resource($process) ? proc_close($process) : -1;
    }
}

/**
 * Test double whose process starts without a stderr pipe.
 */
final readonly class MissingStderrRunner extends ProcessAuditRunner
{
    #[\Override]
    protected function descriptors(): array
    {
        return [0 => ['pipe', 'r'], 1 => ['pipe', 'w']];
    }
}
