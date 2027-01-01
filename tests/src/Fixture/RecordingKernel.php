<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Runtime\Fixture;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Core\TerminableInterface;

/** A terminable kernel that records its request-lifecycle calls and can fail in terminate() or reset(). */
final class RecordingKernel implements KernelInterface, TerminableInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function __construct(
        public readonly ContainerInterface $container,
        private readonly ResponseInterface $response,
        private readonly ?RuntimeException $terminateFailure = null,
        private readonly ?RuntimeException $resetFailure = null,
    ) {}

    #[\Override]
    public function boot(): static
    {
        return $this;
    }

    #[\Override]
    public function configure(): void
    {
        // Nothing to configure: the tests assert the request lifecycle only.
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls[] = 'handle';

        return $this->response;
    }

    #[\Override]
    public function terminate(ServerRequestInterface $request, ResponseInterface $response): void
    {
        $this->calls[] = 'terminate';
        if ($this->terminateFailure !== null) {
            throw $this->terminateFailure;
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->calls[] = 'reset';
        if ($this->resetFailure !== null) {
            throw $this->resetFailure;
        }
    }
}
