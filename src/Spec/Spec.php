<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Support\Name;
use Illuminate\Database\Eloquent\Factories\Factory;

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
     * @var array<string, Fairness>
     */
    public array $fairness = [];

    public string $testFile = '';

    public string $testName = '';

    public int $testLine = 0;

    public function __construct(public readonly string|object $subject) {}

    public function scenario(): bool
    {
        return is_a($this->subject, Scenario::class, true);
    }

    public function subjectName(): string
    {
        return Name::short($this->subjectClass());
    }

    public function subjectClass(): string
    {
        return match (true) {
            $this->subject instanceof Factory => $this->subject->modelName(),
            is_object($this->subject) => $this->subject::class,
            default => $this->subject,
        };
    }

    public function isRefusal(\Throwable $e): bool
    {
        return array_any($this->mayThrow, fn (string $class): bool => $e instanceof $class);
    }

    public function add(Rule $rule): void
    {
        $this->rules[] = $rule;

        foreach ([$rule->when, $rule->check] as $closure) {
            if ($closure instanceof \Closure) {
                $this->closures[] = $closure;
            }
        }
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
