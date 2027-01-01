<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Runtime\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;
use Waffle\Commons\Runtime\Exception\ValidationException;
use WaffleTests\Commons\Runtime\AbstractTestCase;

/**
 * @deprecated since 0.1.0-beta8: tests the deprecated runtime ValidationException (B15); removed with it in 1.0.0-RC1
 */
#[CoversClass(ValidationException::class)]
final class ValidationExceptionTest extends AbstractTestCase
{
    public function testItIsAValidationFailureThatNamesItsField(): void
    {
        $previous = new RuntimeException('cause');
        $exception = new ValidationException(
            'The audit script path must not be empty.',
            'scriptPath',
            previous: $previous,
        );

        static::assertInstanceOf(ValidationExceptionInterface::class, $exception);
        static::assertSame('scriptPath', $exception->getField());
        static::assertSame(422, $exception->getCode());
        static::assertSame($previous, $exception->getPrevious());
    }
}
