<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

use Eznix86\PestStates\Support\Name;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

final class Spec
{
    /**
     * @var array<int|string, mixed>
     */
    public array $constructorArgs = [];

    /**
     * @var list<CallSpec>
     */
    public array $calls = [];

    /**
     * @var list<class-string<\Throwable>>
     */
    public array $mayThrow = [];

    /**
     * @var list<FakeSpec>
     */
    public array $fakes = [];

    /**
     * @var list<FakeMethod>
     */
    public array $helpers = [];

    /**
     * @var list<string>
     */
    public array $ignoring = [];

    /**
     * @var list<string>
     */
    public array $watching = [];

    public bool $mayCrash = false;

    public ?string $connection = null;

    public bool $queue = false;

    /**
     * @var list<string>
     */
    public array $times = [];

    public ?int $maxSteps = null;

    public ?int $maxStates = null;

    public ?bool $strict = null;

    /**
     * @var list<Rule>
     */
    public array $rules = [];

    /**
     * @var list<\Closure>
     */
    public array $closures = [];

    /**
     * @var list<list<int|string>>
     */
    public array $alike = [];

    /**
     * @var array<string, Fairness>
     */
    public array $fairness = [];

    public string $testFile = '';

    public string $testName = '';

    public int $testLine = 0;

    public function __construct(public readonly string|object $subject) {}

    public function subjectName(): string
    {
        $class = match (true) {
            $this->subject instanceof Factory => $this->subject->modelName(),
            is_object($this->subject) => $this->subject::class,
            default => $this->subject,
        };

        return Name::short($class);
    }

    public function isRefusal(\Throwable $e): bool
    {
        return array_any($this->mayThrow, fn (string $class): bool => $e instanceof $class);
    }

    /**
     * @param  list<mixed>  $values
     */
    public function addAlike(array $values): void
    {
        $values = self::alikeValues($values);

        if ($this->liveness() !== []) {
            throw new LogicException('alike() is not supported with liveness rules yet.');
        }

        $keys = array_map(strval(...), $values);

        foreach ($this->alike as $group) {
            $shared = array_intersect($keys, array_map(strval(...), $group));

            if (count($shared) === count($keys) && count($keys) === count($group)) {
                return;
            }

            if ($shared !== []) {
                throw new LogicException(sprintf('alike() lists share the value [%s] without being the same list.', reset($shared)));
            }
        }

        $this->alike[] = $values;
    }

    public function add(Rule $rule): void
    {
        if ($rule->isLiveness() && $this->alike !== []) {
            throw new LogicException(sprintf('alike() is not supported with liveness rules yet, so %s() cannot follow it.', $rule->kind->value));
        }

        $this->rules[] = $rule;

        foreach ([$rule->when, $rule->check] as $closure) {
            if ($closure instanceof \Closure) {
                $this->closures[] = $closure;
            }
        }
    }

    /**
     * @param  list<mixed>  $values
     * @return list<int|string>
     */
    private static function alikeValues(array $values): array
    {
        $checked = [];

        foreach ($values as $value) {
            if (! is_int($value) && ! is_string($value)) {
                throw new LogicException(sprintf('alike() takes strings or ints, [%s] is not one.', get_debug_type($value)));
            }

            $checked[] = $value;
        }

        if (count($checked) < 2 || count(array_unique(array_map(strval(...), $checked))) !== count($checked)) {
            throw new LogicException('alike() needs at least two different values.');
        }

        return $checked;
    }

    public function hasRule(RuleKind $kind): bool
    {
        return $this->firstRule($kind) instanceof Rule;
    }

    /**
     * @return array<int, Rule>
     */
    public function liveness(): array
    {
        return array_filter($this->rules, fn (Rule $rule): bool => $rule->isLiveness());
    }

    public function firstRule(RuleKind $kind): ?Rule
    {
        return array_find($this->rules, fn (Rule $rule): bool => $rule->kind === $kind);
    }
}
