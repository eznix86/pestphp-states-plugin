<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Spec\FakeMethod;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\Snapshot;
use Eznix86\PestStates\Support\Name;
use ReflectionClass;
use Throwable;

final class CoverageNotes
{
    /**
     * @var array<int, true>
     */
    private array $offered = [];

    /**
     * @var array<int, true>
     */
    private array $allowed = [];

    /**
     * @var array<string, array<int, true>>
     */
    private array $reachedOutcomes = [];

    /**
     * @param  list<Option>  $options
     */
    public function __construct(private readonly Spec $spec, private readonly array $options) {}

    /**
     * @param  list<Option>  $options
     */
    public function offer(array $options): void
    {
        foreach ($options as $option) {
            $this->offered[$option->id] = true;
        }
    }

    public function allow(Option $option): void
    {
        $this->allowed[$option->id] = true;
    }

    public function absorb(Run $run): void
    {
        foreach ($run->reachedOutcomes() as $label => $indexes) {
            foreach (array_keys($indexes) as $index) {
                $this->reachedOutcomes[$label][$index] = true;
            }
        }
    }

    /**
     * @param  list<string>  $unwatched
     * @return list<string>
     */
    public function notes(bool $random, array $unwatched): array
    {
        $refused = [];
        $unoffered = [];

        foreach ($this->options as $option) {
            if (isset($this->allowed[$option->id])) {
                continue;
            }

            if (isset($this->offered[$option->id])) {
                $refused[] = $option->label();
            } else {
                $unoffered[] = $option->label();
            }
        }

        return array_values(array_filter([
            $refused === [] ? null : 'Calls never allowed, always refused: '.self::listed($refused),
            $unoffered === [] ? null : 'Calls never offered: '.self::listed($unoffered),
            ($unreached = $this->unreachedOutcomes()) === [] ? null : 'Fake outcomes never reached: '.self::listed($unreached),
            $unwatched === [] ? null : 'Calls write to tables that are not part of the state: '.self::listed($unwatched).'. Add watching(...) so rules see those changes.',
            $random && $this->spec->hasRule(RuleKind::Stall) ? 'toNeverStall() is not checked with --random.' : null,
        ]));
    }

    /**
     * @return list<string>
     */
    public function refusedCalls(): array
    {
        $refused = [];

        foreach ($this->spec->calls as $index => $call) {
            $options = array_filter($this->options, fn (Option $option): bool => $option->call === $index);

            if ($call->exact && array_all($options, fn (Option $option): bool => isset($this->offered[$option->id]) && ! isset($this->allowed[$option->id]))) {
                $refused[] = $call->method;
            }
        }

        return $refused;
    }

    /**
     * @return list<string>
     */
    private function unreachedOutcomes(): array
    {
        $snapshot = new Snapshot;
        $subject = is_string($this->spec->subject) ? $this->spec->subject : null;
        $unreached = [];

        $methods = [
            ...array_merge(...array_map(fn (FakeSpec $fake): array => array_map(fn (FakeMethod $method): array => [$fake->class, $method], $fake->methods), $this->spec->fakes)),
            ...array_map(fn (FakeMethod $method): array => [$subject ?? '', $method], $subject === null ? [] : $this->spec->helpers),
        ];

        foreach ($methods as [$class, $method]) {
            $label = Run::label($class, $method->name);

            foreach ($method->outcomes as $index => $outcome) {
                if (! isset($this->reachedOutcomes[$label][$index])) {
                    $unreached[] = sprintf('%s::%s → %s', Name::short($class), $method->name, $outcome instanceof Throwable ? (new ReflectionClass($outcome))->getShortName() : $snapshot->short($outcome));
                }
            }
        }

        return $unreached;
    }

    /**
     * @param  list<string>  $items
     */
    private static function listed(array $items): string
    {
        $items = array_values(array_unique($items));

        return count($items) > 8 ? implode(', ', array_slice($items, 0, 8)).sprintf(' and %d more', count($items) - 8) : implode(', ', $items);
    }
}
