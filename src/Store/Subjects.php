<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Support\Mocks;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LogicException;
use Mockery\Container as Mockery;
use ReflectionClass;

final class Subjects
{
    private ?Application $app = null;

    private ?Spec $spec = null;

    private ?Mockery $mockery = null;

    private ?FakeBinder $binder = null;

    private ?Model $model = null;

    private ?object $service = null;

    public function open(Spec $spec, Run $run, Application $app): void
    {
        $this->spec = $spec;
        $this->app = $app;
        $this->mockery = Mocks::container();
        $this->binder = new FakeBinder($run);

        foreach ($spec->fakes as $fake) {
            $mock = $this->mockery->mock($fake->class);
            $this->binder->bind($mock, $fake->class, $fake->methods);
            $app->instance($fake->class, $mock);
        }
    }

    public function create(): void
    {
        $spec = $this->spec ?? throw new LogicException('The store was not started.');
        $subject = $spec->subject;

        if ($subject instanceof Factory) {
            $model = $subject->create();
            $this->model = $model instanceof Model ? $model : throw new LogicException('The factory must create one model. Remove count() from it.');
        } elseif (is_object($subject)) {
            $this->service = Clones::of($subject);
        } else {
            $this->service = $this->build($spec);
        }

        if ($this->service instanceof Scenario) {
            (new Invocation($this->app ?? throw new LogicException('The store was not started.')))->call($this->service, 'start', []);
        }
    }

    public function isScenario(): bool
    {
        return $this->service instanceof Scenario;
    }

    public function model(): ?Model
    {
        return $this->model;
    }

    public function subject(): object
    {
        return $this->model instanceof Model ? $this->fresh($this->model) : $this->service();
    }

    public function current(): ?object
    {
        return $this->model instanceof Model ? $this->model->fresh() : $this->service();
    }

    public function copy(): ?object
    {
        if (! $this->model instanceof Model) {
            return Clones::deep($this->service());
        }

        $before = $this->model->fresh();

        if ($before instanceof Model) {
            $before->preventsLazyLoading = true;
        }

        return $before;
    }

    public function service(): object
    {
        return $this->service ?? throw new InvalidArgumentException('The store was not started.');
    }

    public function fresh(Model $model): Model
    {
        return $model->fresh() ?? $model;
    }

    public function target(Step $step, Scope $scope, int $id): object
    {
        if ($this->model instanceof Model) {
            return $this->fresh($this->model);
        }

        return $step->times === 1 ? $this->service() : $scope->within($id, fn (): object => $this->rebuilt());
    }

    public function close(): void
    {
        $this->model = null;
        $this->service = null;
        $this->binder = null;
        $this->mockery?->mockery_close();
        $this->mockery = null;
    }

    private function rebuilt(): object
    {
        $spec = $this->spec ?? throw new LogicException('The store was not started.');

        return is_object($spec->subject) ? Clones::of($spec->subject) : $this->build($spec);
    }

    private function resolve(string $type): ?object
    {
        $app = $this->app ?? throw new LogicException('The store was not started.');

        if (! $app->bound($type) && (! class_exists($type) || ! (new ReflectionClass($type))->isInstantiable())) {
            return null;
        }

        $service = $app->make($type);

        return is_object($service) ? $service : null;
    }

    private function build(Spec $spec): object
    {
        $app = $this->app ?? throw new LogicException('The store was not started.');
        $class = $spec->subject;
        assert(is_string($class));

        if (! class_exists($class)) {
            throw new InvalidArgumentException(sprintf('Class [%s] does not exist.', $class));
        }

        if ($spec->helpers === []) {
            return $app->make($class, $this->named($class, $spec->constructorArgs));
        }

        $autowire = new Autowire($this->resolve(...));

        return ($this->binder ?? throw new LogicException('The store was not started.'))->partial($this->mockery ?? throw new LogicException('The store was not started.'), $class, $autowire->arguments($class, $spec->constructorArgs), $spec->helpers);
    }

    /**
     * @param  class-string  $class
     * @param  array<int|string, mixed>  $given
     * @return array<string, mixed>
     */
    private function named(string $class, array $given): array
    {
        $parameters = (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [];
        $named = [];

        foreach ($given as $key => $value) {
            $name = is_int($key) ? ($parameters[$key] ?? null)?->getName() : $key;

            if ($name === null) {
                throw new InvalidArgumentException(sprintf('[%s] has no constructor parameter at position %d.', $class, $key));
            }

            $named[$name] = $value;
        }

        return $named;
    }
}
