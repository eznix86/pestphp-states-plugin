<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use Eznix86\PestStates\Clock;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\State;
use Eznix86\PestStates\Support\MethodCall;
use Eznix86\PestStates\Support\Mocks;
use InvalidArgumentException;
use LogicException;
use Mockery\Container;

final class ObjectStore implements Store
{
    private ?object $subject = null;

    private ?Container $container = null;

    private ?Clock $clock = null;

    private Snapshot $snapshot;

    private ?Statics $statics = null;

    public function __construct()
    {
        $this->snapshot = new Snapshot;
    }

    public function start(Spec $spec, Run $run): void
    {
        $this->stop();
        $this->statics = Statics::save();
        $this->snapshot = new Snapshot($spec->ignoring);
        $this->container = Mocks::container();
        $this->clock = $spec->times === [] ? null : new Clock;

        $binder = new FakeBinder($run);
        $fakes = [];

        foreach ($spec->fakes as $fake) {
            $mock = $this->container->mock($fake->class);
            $binder->bind($mock, $fake->class, $fake->methods);
            $fakes[$fake->class] = $mock;
        }

        $autowire = new Autowire(fn (string $type): ?object => array_find($fakes, fn (object $fake, string $class): bool => is_a($class, $type, true)));
        $this->subject = $this->build($spec, $binder, $autowire);
    }

    public function call(Step $step, ?Closure $atCommit = null): void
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

    public function current(): object
    {
        return $this->subject();
    }

    public function state(): State
    {
        throw new LogicException('A State rule needs a booted Laravel app with a database.');
    }

    public function frozenState(): State
    {
        throw new LogicException('A State rule needs a booted Laravel app with a database.');
    }

    public function copy(): object
    {
        return Clones::deep($this->subject());
    }

    public function jobs(): array
    {
        return [];
    }

    public function fingerprint(): string
    {
        return md5($this->snapshot->fingerprint($this->subject()).($this->clock?->fingerprint() ?? '').(new SharedState([]))->fingerprint());
    }

    public function snapshot(): array
    {
        return $this->snapshot->display($this->subject());
    }

    public function unwatchedWrites(): array
    {
        return [];
    }

    public function lastWrite(): ?array
    {
        return null;
    }

    public function stop(): void
    {
        $this->clock?->restore();
        $this->clock = null;
        $this->subject = null;
        $this->container?->mockery_close();
        $this->container = null;
        $this->statics?->restore();
        $this->statics = null;
    }

    private function build(Spec $spec, FakeBinder $binder, Autowire $autowire): object
    {
        if (is_object($spec->subject)) {
            return Clones::of($spec->subject);
        }

        $class = $spec->subject;

        if (! class_exists($class)) {
            throw new InvalidArgumentException(sprintf('Class [%s] does not exist.', $class));
        }

        if ($spec->helpers === []) {
            return $autowire->make($class, $spec->constructorArgs);
        }

        return $binder->partial($this->container ?? throw new LogicException('The store was not started.'), $class, $autowire->arguments($class, $spec->constructorArgs), $spec->helpers);
    }
}
