<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use BadMethodCallException;
use Closure;
use Eznix86\PestStates\Spec\Spec;
use InvalidArgumentException;
use Pest\Expectation;
use Pest\Expectations\OppositeExpectation;
use Pest\TestSuite;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakMap;

final class Expectations
{
    private const array METHODS = [
        'with', 'canReceive', 'once', 'twice', 'times', 'atMost', 'mayThrow', 'fake', 'shouldReceive',
        'mayReturn', 'ignoring', 'concurrently', 'watching', 'onConnection', 'withQueue', 'atTimes', 'mayCrash', 'maxSteps', 'maxStates', 'strict', 'toNever', 'onEveryStep', 'whenever', 'toEndUp', 'toNeverStall', 'toEventually', 'toAlwaysEventually', 'toEventuallyAlways', 'fairly', 'stronglyFairly',
    ];

    /**
     * @var WeakMap<Expectation<mixed>, Builder>|null
     */
    private static ?WeakMap $builders = null;

    public static function register(): void
    {
        foreach (self::METHODS as $method) {
            expect()->extend($method, function (mixed ...$arguments) use ($method): Expectation {
                /** @var Expectation<mixed> $this */
                Expectations::dispatch($this, $method, $arguments);

                return $this;
            });
        }
    }

    /**
     * @param  Expectation<mixed>  $expectation
     * @param  array<int|string, mixed>  $arguments
     */
    public static function dispatch(Expectation $expectation, string $method, array $arguments): void
    {
        $negated = self::isNegated($expectation);

        if ($negated && $method !== 'toNever') {
            throw new BadMethodCallException(sprintf('not->%s() is not supported. Only not->toNever() is.', $method));
        }

        $builder = self::builder($expectation);

        try {
            if ($negated) {
                $check = $arguments[0] ?? null;

                if (! $check instanceof Closure) {
                    throw new InvalidArgumentException('not->toNever() takes a closure.');
                }

                $builder->toNever($check, negated: true);
            } else {
                $callable = [$builder, $method];

                if (! is_callable($callable)) {
                    throw new BadMethodCallException(sprintf('Builder has no method [%s].', $method));
                }

                $callable(...$arguments);
            }
        } catch (\Throwable $e) {
            $builder->disarm();

            throw $e;
        }

        if ($negated) {
            throw new ExpectationFailedException('not->toNever() registered.');
        }
    }

    /**
     * @param  Expectation<mixed>  $expectation
     */
    private static function builder(Expectation $expectation): Builder
    {
        self::$builders ??= new WeakMap;

        if (! isset(self::$builders[$expectation])) {
            $subject = $expectation->value;

            if (! is_string($subject) && ! is_object($subject)) {
                throw new InvalidArgumentException('expect() needs a class name or an instance to explore.');
            }

            $spec = new Spec($subject);
            $caller = Location::callerFrame();
            $spec->testFile = $caller['file'];
            $spec->testLine = $caller['line'];
            $spec->testName = self::testName();

            self::$builders[$expectation] = new Builder($spec);
        }

        return self::$builders[$expectation];
    }

    /**
     * @param  Expectation<mixed>  $expectation
     */
    private static function isNegated(Expectation $expectation): bool
    {
        foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 8), 1) as $frame) {
            $object = $frame['object'] ?? null;

            if ($object instanceof OppositeExpectation && (new ReflectionProperty($object, 'original'))->getValue($object) === $expectation) {
                return true;
            }
        }

        return false;
    }

    private static function testName(): string
    {
        $test = TestSuite::getInstance()->test;

        $name = $test instanceof TestCase && method_exists($test, 'getPrintableTestCaseMethodName') ? $test->getPrintableTestCaseMethodName() : null;

        return is_string($name) ? $name : 'exploration';
    }
}
