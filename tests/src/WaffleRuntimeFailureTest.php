<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Runtime;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Http\GlobalsFactoryInterface;
use Waffle\Commons\Contracts\Http\ResponseEmitterInterface;
use Waffle\Commons\Runtime\WaffleRuntime;
use WaffleTests\Commons\Runtime\Fixture\RecordingKernel;

/**
 * The failure rules of RuntimeInterface::loop() (D-140): a throw from emit() or terminate() is reported and the
 * worker keeps serving; a failed reset() propagates and ends the worker.
 */
#[CoversClass(WaffleRuntime::class)]
final class WaffleRuntimeFailureTest extends AbstractTestCase
{
    public function testAnEmitterThatThrowsIsReportedAndTheRequestStillTerminatesAndResets(): void
    {
        $failure = new RuntimeException('The client went away.');
        $emitter = $this->createStub(ResponseEmitterInterface::class);
        $emitter->method('emit')->willThrowException($failure);
        $kernel = $this->kernel();

        new WaffleRuntime($this->globals(), $emitter, $this->loggerExpecting($failure))->loop($kernel);

        static::assertSame(['handle', 'terminate', 'reset'], $kernel->calls);
    }

    public function testATerminateThatThrowsIsReportedAndTheRequestStillResets(): void
    {
        $failure = new RuntimeException('A deferred job failed.');
        $kernel = $this->kernel(terminateFailure: $failure);
        $runtime = new WaffleRuntime(
            $this->globals(),
            $this->createStub(ResponseEmitterInterface::class),
            $this->loggerExpecting($failure),
        );

        $runtime->loop($kernel);

        static::assertSame(['handle', 'terminate', 'reset'], $kernel->calls);
    }

    public function testWithoutALoggerAFailureIsStillContained(): void
    {
        $kernel = $this->kernel(terminateFailure: new RuntimeException('A deferred job failed.'));

        new WaffleRuntime($this->globals(), $this->createStub(ResponseEmitterInterface::class))->loop($kernel);

        static::assertSame(['handle', 'terminate', 'reset'], $kernel->calls);
    }

    public function testAFailedResetEndsTheWorker(): void
    {
        $kernel = $this->kernel(resetFailure: new RuntimeException('A connection could not be released.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A connection could not be released.');

        new WaffleRuntime($this->globals(), $this->createStub(ResponseEmitterInterface::class))->loop($kernel);
    }

    private function kernel(
        ?RuntimeException $terminateFailure = null,
        ?RuntimeException $resetFailure = null,
    ): RecordingKernel {
        return new RecordingKernel(
            $this->createStub(ContainerInterface::class),
            $this->createStub(ResponseInterface::class),
            $terminateFailure,
            $resetFailure,
        );
    }

    private function globals(): GlobalsFactoryInterface
    {
        $globals = $this->createStub(GlobalsFactoryInterface::class);
        $globals->method('createFromGlobals')->willReturn($this->createStub(ServerRequestInterface::class));

        return $globals;
    }

    private function loggerExpecting(RuntimeException $failure): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('the worker keeps serving'), $this->identicalTo(['exception' => $failure]));

        return $logger;
    }
}
