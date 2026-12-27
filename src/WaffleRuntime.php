<?php

declare(strict_types=1);

namespace Waffle\Commons\Runtime;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Core\TerminableInterface;
use Waffle\Commons\Contracts\Http\GlobalsFactoryInterface;
use Waffle\Commons\Contracts\Http\ResponseEmitterInterface;
use Waffle\Commons\Contracts\Runtime\RuntimeInterface;

/**
 * WaffleRuntime is a purely agnostic application runner for FrankenPHP worker mode.
 * Outside worker mode (CLI, tests, FrankenPHP classic mode) it handles exactly one
 * request per invocation, so the same front controller works in both modes.
 *
 * Its sole responsibility is to orchestrate the request lifecycle:
 * 1. Boot the Kernel ONCE when the worker starts.
 * 2. For each incoming request: build the Request, handle it, emit the Response.
 * 3. RELEASE all request-scoped state after EVERY request, before the next loop.
 *
 * Lifecycle invariant (ΔM = 0): boot-time state is initialized once, outside the
 * loop; request-scoped state is reset after every request — never deferred to
 * worker shutdown. This is what prevents User-Context, open-transaction, and
 * prepared-statement bleed from request N into request N+1.
 *
 * Failures follow {@see RuntimeInterface::loop()}: a request that cannot be built, a kernel that throws, and a
 * throw from the emitter or from terminate() are reported through the PSR-3 logger, and the worker keeps serving; a
 * failed reset() propagates and ends the worker, since state that could not be released must not reach the next
 * request. The logger is optional, but without one these failures leave no trace: pass the application's.
 *
 * It contains NO concrete domain dependencies, ensuring maximum decoupling.
 */
final class WaffleRuntime implements RuntimeInterface
{
    /**
     * Backstop cycle-collector cadence for cyclic per-request graphs (PSR-15
     * handler chains, PSR-7 message graphs) the refcounter cannot free
     * synchronously at scope exit.
     */
    private const int GC_INTERVAL = 50;

    /** Last-resort status when the factory refuses a malformed request. */
    private const int STATUS_BAD_REQUEST = 400;

    /** Last-resort status when the request cannot be built for another reason, or when the kernel throws. */
    private const int STATUS_SERVER_ERROR = 500;

    public function __construct(
        private readonly GlobalsFactoryInterface $globalsFactory,
        private readonly ResponseEmitterInterface $emitter,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    #[\Override]
    public function loop(KernelInterface $kernel, int $maxRequests = 500): void
    {
        // 1. BOOT ONCE: initialize the kernel (Container, Config, Routes). Pure
        //    boot-time state — this runs only when the worker starts.
        $kernel->boot()->configure();

        // 2. Allocation-stable handler: built once and reused for every request so
        //    the loop body itself contributes no per-iteration garbage.
        $handler = function () use ($kernel): void {
            $request = null;
            $response = null;

            try {
                // Build a fresh PSR-7 request from the per-request superglobals
                // FrankenPHP repopulates inside this callback. This runs before any
                // error-handling middleware exists, so a request the factory refuses
                // (a method that is not a token, for example) is answered here.
                try {
                    $request = $this->globalsFactory->createFromGlobals();
                } catch (InvalidArgumentException $refusal) {
                    $this->refuse($refusal);

                    return;
                } catch (Throwable $failure) {
                    $this->fail('The request could not be built (500).', $failure);

                    return;
                }

                // Hot path: turn the Request into a Response via the Kernel. A throw
                // here escaped the kernel's own error handling: last-resort 500.
                try {
                    $response = $kernel->handle($request);
                } catch (Throwable $failure) {
                    $this->fail('The kernel threw instead of answering (500).', $failure);

                    return;
                }

                // Emit the Response, then run the kernel's post-response work.
                $this->finish($kernel, $request, $response);
            } finally {
                // ΔM=0 INVARIANT — release request-scoped state AFTER each request
                // (even on throw), before the next iteration. This is the single
                // step that keeps the resident worker stateless across requests.
                $kernel->reset();

                // Absolute resource destruction: drop the per-request body file
                // descriptors now instead of waiting for refcount/GC of the
                // (possibly cyclic) message graph.
                $this->closeMessageStreams($request, $response);

                unset($request, $response);
            }
        };

        $requestCount = 0;

        // Worker mode is certain when FrankenPHP exports its flag. Without it, the
        // first frankenphp_handle_request() call settles the mode (see
        // handleFirstRequest()).
        $workerConfirmed = self::runsAsWorker();

        // 3. LOOP MANY: process incoming requests.
        do {
            // Unqualified calls let namespace-level test shims override these;
            // PHP falls back to the global function when no namespace-local
            // definition exists, so production behavior is unaffected.
            if (!function_exists('frankenphp_handle_request')) {
                // Not FrankenPHP (CLI, tests): handle exactly the one current
                // request (the reset still happens inside the handler's finally),
                // then leave.
                $handler();
                break;
            }

            if ($workerConfirmed) {
                // Worker mode: block until a request arrives. On the shutdown signal
                // the handler is NOT invoked, so no spurious reset runs that iteration.
                $running = frankenphp_handle_request($handler);
            } else {
                $running = self::handleFirstRequest($handler);
                if ($running === null) {
                    // FrankenPHP classic mode: the one current request was served.
                    break;
                }

                $workerConfirmed = true;
            }

            if (!$running) {
                break;
            }

            // Backstop GC for cyclic per-request garbage.
            if ((++$requestCount % self::GC_INTERVAL) === 0) {
                gc_collect_cycles();
            }
        } while ($requestCount < $maxRequests);
    }

    /**
     * Recent FrankenPHP versions export FRANKENPHP_WORKER=1 to the process
     * environment of worker scripts only — readable at boot and inside every
     * request, absent in classic mode. The process environment, not $_SERVER: the
     * request superglobals are repopulated per request and no longer carry the
     * flag. Older versions do not export it at all (measured: absent on 1.12.2,
     * present on 1.12.7), so a missing flag proves nothing on its own — see
     * handleFirstRequest().
     */
    private static function runsAsWorker(): bool
    {
        $flag = getenv('FRANKENPHP_WORKER');

        return $flag !== false && $flag !== '' && $flag !== '0';
    }

    /**
     * Settles the mode on the first call when the FRANKENPHP_WORKER flag is absent,
     * by asking FrankenPHP itself. Outside worker mode, frankenphp_handle_request()
     * throws a RuntimeException ("called while not in worker mode") BEFORE it calls
     * the handler — measured identically on 1.12.2 and 1.12.7. A refusal with the
     * handler untouched therefore means classic mode: the one current request is
     * served directly and null is returned. Otherwise the call's own result is
     * returned (true: keep looping, false: worker shutdown). A throw after the
     * handler ran is the handler's own failure and propagates unchanged.
     *
     * @param Closure(): void $handler
     */
    private static function handleFirstRequest(Closure $handler): ?bool
    {
        $invoked = false;

        try {
            return frankenphp_handle_request(static function () use ($handler, &$invoked): void {
                $invoked = true;
                $handler();
            });
        } catch (RuntimeException $refusal) {
            if ($invoked) {
                throw $refusal;
            }
        }

        $handler();

        return null;
    }

    /**
     * Emits the response, then runs the post-response hook (terminate): heavy work runs AFTER the client holds
     * the response, BEFORE request-state reset, and is skipped for a kernel that is not terminable. The client
     * may already hold the response, so a throw from either step is reported and not rethrown (D-140): the
     * worker keeps serving, and terminate() still runs after a failed emit, once for the request the kernel
     * handled.
     *
     * Under FrankenPHP the client holds the response only once the request is finished: FrankenPHP sends what
     * the emitter wrote when the request's handler returns, so without frankenphp_finish_request() the client
     * would wait for every task terminate() runs. The call hands the response over first, after a failed emit
     * too (part of it may have been sent). Another SAPI (the CLI, the tests) has no such request to finish.
     */
    private function finish(KernelInterface $kernel, ServerRequestInterface $request, ResponseInterface $response): void
    {
        try {
            $this->emitter->emit($response);
        } catch (Throwable $failure) {
            $this->logger?->error('Emitting the response failed; the worker keeps serving.', ['exception' => $failure]);
        }

        if (function_exists('frankenphp_finish_request')) {
            frankenphp_finish_request();
        }

        if (!$kernel instanceof TerminableInterface) {
            return;
        }

        try {
            $kernel->terminate($request, $response);
        } catch (Throwable $failure) {
            $this->logger?->error('The kernel\'s post-response work failed; the worker keeps serving.', [
                'exception' => $failure,
            ]);
        }
    }

    /**
     * Answers a malformed request, then leaves a notice, as the error handler does for a client error. The entry
     * names the check that refused it, not the exception's message, which can repeat what the client sent.
     */
    private function refuse(InvalidArgumentException $refusal): void
    {
        self::emitFallback(self::STATUS_BAD_REQUEST, 'Bad Request');

        $this->logger?->notice('The request is malformed (400).', [
            'exception' => $refusal::class,
            'file' => $refusal->getFile(),
            'line' => $refusal->getLine(),
        ]);
    }

    /**
     * Answers a server fault, then reports it: no other code saw it, so this entry is its only trace. The client is
     * answered first, whatever the logger does.
     */
    private function fail(string $message, Throwable $failure): void
    {
        self::emitFallback(self::STATUS_SERVER_ERROR, 'Internal Server Error');

        $this->logger?->critical($message, ['exception' => $failure]);
    }

    /**
     * Last-resort response written straight to the SAPI, with a fixed body and no
     * detail of the failure: nothing of the request graph is trusted at this point,
     * the emitter included. Skipped when output has already started.
     */
    private static function emitFallback(int $status, string $body): void
    {
        if (headers_sent()) {
            return;
        }

        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $body;
    }

    /**
     * Fail-safe, idempotent destruction of the request/response body streams so
     * the underlying file descriptors are released immediately at request end
     * rather than lingering until the next cycle-collector pass.
     */
    private function closeMessageStreams(?ServerRequestInterface $request, ?ResponseInterface $response): void
    {
        $request?->getBody()->close();
        $response?->getBody()->close();
    }
}
