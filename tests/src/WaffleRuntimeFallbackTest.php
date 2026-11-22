<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Runtime;

use InvalidArgumentException;
use phpmock\phpunit\PHPMock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Http\GlobalsFactoryInterface;
use Waffle\Commons\Contracts\Http\ResponseEmitterInterface;
use Waffle\Commons\Runtime\WaffleRuntime;

/**
 * The last-resort response: a failure the kernel's own error handling cannot see
 * (building the request) or could not contain (handle() itself throwing) becomes a
 * fixed response with no detail, instead of an exception thrown out of the worker's
 * request handler.
 */
#[CoversClass(WaffleRuntime::class)]
final class WaffleRuntimeFallbackTest extends AbstractTestCase
{
    use PHPMock;

    private const string RUNTIME_NAMESPACE = 'Waffle\Commons\Runtime';

    /** @var list<string> */
    private array $headers = [];

    private ?int $status = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        // php-mock: the namespaced fallbacks must exist BEFORE the first unqualified
        // call in the runtime namespace, or PHP binds the globals for good.
        self::defineFunctionMock(self::RUNTIME_NAMESPACE, 'headers_sent');
        self::defineFunctionMock(self::RUNTIME_NAMESPACE, 'http_response_code');
        self::defineFunctionMock(self::RUNTIME_NAMESPACE, 'header');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->headers = [];
        $this->status = null;
    }

    /**
     * @return iterable<string, array{0: Throwable}>
     */
    public static function requestConstructionFailures(): iterable
    {
        // A Host header with an out-of-range port: the URI refuses it.
        yield 'hostile Host port' => [new InvalidArgumentException(
            'Invalid port: 99999. Must be between 1 and 65535.',
        )];
        // A request method the factory refuses.
        yield 'refused request method' => [new InvalidArgumentException('Unsupported HTTP method "BREW".')];
        yield 'any other failure' => [new RuntimeException('boom')];
    }

    #[DataProvider('requestConstructionFailures')]
    public function testARequestThatCannotBeBuiltIsAnsweredWithAFixed400(Throwable $failure): void
    {
        $this->recordNativeOutput(headersSent: false);

        $kernel = $this->kernelExpectingReset();
        $kernel->expects($this->never())->method('handle');

        $globalsFactory = $this->createMock(GlobalsFactoryInterface::class);
        $globalsFactory->expects($this->once())->method('createFromGlobals')->willThrowException($failure);

        $emitter = $this->createMock(ResponseEmitterInterface::class);
        $emitter->expects($this->never())->method('emit');

        $this->expectOutputString('Bad Request');

        new WaffleRuntime($globalsFactory, $emitter)->loop($kernel);

        static::assertSame(400, $this->status);
        static::assertSame(['Content-Type: text/plain; charset=utf-8', 'Cache-Control: no-store'], $this->headers);
    }

    public function testAKernelThatThrowsIsAnsweredWithAFixed500WithoutDetail(): void
    {
        $this->recordNativeOutput(headersSent: false);

        $kernel = $this->kernelExpectingReset();
        $kernel->expects($this->once())->method('handle')->willThrowException(new RuntimeException('secret detail'));

        $globalsFactory = $this->createMock(GlobalsFactoryInterface::class);
        $globalsFactory
            ->expects($this->once())
            ->method('createFromGlobals')
            ->willReturn($this->createStub(ServerRequestInterface::class));

        $emitter = $this->createMock(ResponseEmitterInterface::class);
        $emitter->expects($this->never())->method('emit');

        $this->expectOutputString('Internal Server Error');

        new WaffleRuntime($globalsFactory, $emitter)->loop($kernel);

        static::assertSame(500, $this->status);
        static::assertSame(['Content-Type: text/plain; charset=utf-8', 'Cache-Control: no-store'], $this->headers);
    }

    public function testNothingIsWrittenOnceHeadersAreAlreadySent(): void
    {
        $this->recordNativeOutput(headersSent: true);

        $kernel = $this->kernelExpectingReset();

        $globalsFactory = $this->createMock(GlobalsFactoryInterface::class);
        $globalsFactory
            ->expects($this->once())
            ->method('createFromGlobals')
            ->willThrowException(new InvalidArgumentException('Invalid port'));

        $emitter = $this->createMock(ResponseEmitterInterface::class);
        $emitter->expects($this->never())->method('emit');

        $this->expectOutputString('');

        new WaffleRuntime($globalsFactory, $emitter)->loop($kernel);

        static::assertNull($this->status);
        static::assertSame([], $this->headers);
    }

    /**
     * @return KernelInterface&MockObject
     */
    private function kernelExpectingReset(): KernelInterface
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('boot')->willReturnSelf();
        $kernel->expects($this->once())->method('configure');
        // ΔM=0: the request-scoped state is released even on the fallback path.
        $kernel->expects($this->once())->method('reset');

        return $kernel;
    }

    private function recordNativeOutput(bool $headersSent): void
    {
        $this
            ->getFunctionMock(self::RUNTIME_NAMESPACE, 'headers_sent')
            ->expects($this->once())
            ->willReturn($headersSent);
        $this
            ->getFunctionMock(self::RUNTIME_NAMESPACE, 'http_response_code')
            ->expects($headersSent ? $this->never() : $this->once())
            ->willReturnCallback(function (int $code): bool {
                $this->status = $code;

                return true;
            });
        $this
            ->getFunctionMock(self::RUNTIME_NAMESPACE, 'header')
            ->expects($headersSent ? $this->never() : $this->exactly(2))
            ->willReturnCallback(function (string $header): void {
                $this->headers[] = $header;
            });
    }
}
