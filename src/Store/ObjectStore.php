<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Clock;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Support\MethodCall;
use Eznix86\PestStates\Support\Mocks;
use InvalidArgumentException;
use LogicException;
use Mockery\Container;
use Mockery\MockInterface;

final class ObjectStore implements Store
{
    private ?object $subject = null;

    private ?Container $container = null;

    private ?Clock $clock = null;

    private Snapshot $snapshot;

    public function __construct()
    {
        $this->snapshot = new Snapshot;
    }

    public function start(Spec $spec, Run $run): void
    {
        $this->stop();
        $this->snapshot = new Snapshot($spec->ignoring);
        $this->container = Mocks::container();
        $this->clock = $spec->times === [] ? null : new Clock;

        $fakes = [];

        foreach ($spec->fakes as $fake) {
            $mock = $this->container->mock($fake->class);

            foreach ($fake->methods as $method) {
                $outcomes = $method->outcomes;
                $class = $fake->class;
                $name = $method->name;

                $mock->shouldReceive($name)->andReturnUsing(
                    fn (mixed ...$arguments): mixed => $run->fake($class, $name, $outcomes, array_values($arguments))
                );
            }

            $fakes[$fake->class] = $mock;
        }

        $this->subject = $this->build($spec, $run, new Autowire($fakes));
    }

    public function call(Step $step): void
    {
        if ($step->times > 1) {
            throw new LogicException('concurrently() needs a Laravel app with a database.');
        }

        $this->clock?->apply($step);
        MethodCall::invoke($this->subject(), $step->method, $step->arguments);
    }

    public function subject(): object
    {
        return $this->subject ?? throw new InvalidArgumentException('The store was not started.');
    }

    public function copy(): object
    {
        return Clones::of($this->subject());
    }

    public function jobs(): array
    {
        return [];
    }

    public function fingerprint(): string
    {
        return md5($this->snapshot->fingerprint($this->subject()).($this->clock?->fingerprint() ?? ''));
    }

    public function snapshot(): array
    {
        return $this->snapshot->display($this->subject());
    }

    public function stop(): void
    {
        $this->clock?->restore();
        $this->clock = null;
        $this->subject = null;
        $this->container?->mockery_close();
        $this->container = null;
    }

    private function build(Spec $spec, Run $run, Autowire $autowire): object
    {
        if (is_object($spec->subject)) {
            if ($spec->helpers !== []) {
                throw new InvalidArgumentException('shouldReceive() on the subject needs a class, not an instance.');
            }

            return Clones::of($spec->subject);
        }

        $class = $spec->subject;

        if (! class_exists($class)) {
            throw new InvalidArgumentException(sprintf('Class [%s] does not exist.', $class));
        }

        if ($spec->helpers === []) {
            return $autowire->make($class, $spec->constructorArgs);
        }

        $mock = $this->container?->mock($class, $autowire->arguments($class, $spec->constructorArgs));
        assert($mock instanceof MockInterface);
        $mock->makePartial()->shouldAllowMockingProtectedMethods();

        foreach ($spec->helpers as $helper) {
            $outcomes = $helper->outcomes;
            $name = $helper->name;

            $mock->shouldReceive($name)->andReturnUsing(
                fn (mixed ...$arguments): mixed => $run->fake($class, $name, $outcomes, array_values($arguments))
            );
        }

        return $mock;
    }
}
