<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Result\FakeCall;
use LogicException;
use Throwable;

class Run
{
    /**
     * @var list<int>
     */
    private array $taken = [];

    /**
     * @var list<array{position: int, count: int, step: int}>
     */
    private array $defaults = [];

    /**
     * @var list<FakeCall>
     */
    private array $fakeCalls = [];

    /**
     * @var list<array{int, list<Option>}>
     */
    private array $trail = [];

    private int $cursor = 0;

    private int $step = 0;

    /**
     * @var array<string, array<int, true>>
     */
    private array $reached = [];

    /**
     * @param  list<int>  $prefix
     */
    public function __construct(private readonly array $prefix = [], private readonly bool $reducible = true) {}

    public function reduces(): bool
    {
        return $this->reducible;
    }

    public function exhausted(): bool
    {
        return $this->cursor >= count($this->prefix);
    }

    public function chooseIndex(string $label, int $count): int
    {
        $index = $this->choose($label, range(0, $count - 1));

        return is_int($index) ? $index : throw new LogicException(sprintf('Choice [%s] did not give an index.', $label));
    }

    /**
     * @param  list<Option>  $available
     */
    public function chooseCall(array $available): int
    {
        $position = count($this->taken);
        $index = $this->chooseIndex('call', count($available));
        $this->trail[] = [$position, $available];

        return $index;
    }

    /**
     * @return list<array{int, list<Option>}>
     */
    public function trail(): array
    {
        return $this->trail;
    }

    /**
     * @param  list<string>  $options
     */
    public function chooseText(string $label, array $options): string
    {
        $choice = $this->choose($label, $options);

        return is_string($choice) ? $choice : throw new LogicException(sprintf('Choice [%s] did not give text.', $label));
    }

    /**
     * @param  list<int>  $options
     */
    public function schedule(array $options): int
    {
        $event = $this->choose('schedule', $options);

        return is_int($event) ? $event : throw new LogicException('Choice [schedule] did not give a request.');
    }

    /**
     * @param  list<mixed>  $options
     */
    public function choose(string $label, array $options): mixed
    {
        $count = count($options);

        if ($count === 0) {
            throw new LogicException(sprintf('Choice [%s] has no options.', $label));
        }

        $index = $this->index($label, $count);
        $this->record($index, $count);

        return $options[$index];
    }

    protected function record(int $index, int $count): void
    {
        if ($this->exhausted()) {
            $this->defaults[] = ['position' => $this->cursor, 'count' => $count, 'step' => $this->step];
        }

        $this->taken[] = $index;
        $this->cursor++;
    }

    protected function index(string $label, int $count): int
    {
        return $this->within($label, $this->prefix[$this->cursor] ?? 0, $count);
    }

    protected function within(string $label, int $index, int $count): int
    {
        return $index < $count ? $index : throw new LogicException(sprintf('Choice [%s] changed between runs: option %d of %d. The subject is not deterministic.', $label, $index, $count));
    }

    /**
     * @param  class-string  $class
     * @param  list<mixed>  $outcomes
     * @param  list<mixed>  $arguments
     */
    public function fake(string $class, string $method, array $outcomes, array $arguments): mixed
    {
        $label = self::label($class, $method);
        $outcome = $this->choose($label, $outcomes);

        foreach (array_keys($outcomes, $outcome, true) as $index) {
            $this->reached[$label][$index] = true;
        }

        $site = Location::callerFrame();

        $this->fakeCalls[] = new FakeCall($class, $method, $arguments, $outcome, $site['file'], $site['line']);

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * @return array<string, array<int, true>>
     */
    public function reachedOutcomes(): array
    {
        return $this->reached;
    }

    public static function label(string $class, string $method): string
    {
        return $class.'::'.$method;
    }

    public function beginStep(): void
    {
        $this->step++;
        $this->fakeCalls = [];
    }

    /**
     * @return list<FakeCall>
     */
    public function fakeCalls(): array
    {
        return $this->fakeCalls;
    }

    /**
     * @return list<int>
     */
    public function taken(): array
    {
        return $this->taken;
    }

    /**
     * @return list<array{position: int, count: int, step: int}>
     */
    public function defaults(): array
    {
        return $this->defaults;
    }
}
