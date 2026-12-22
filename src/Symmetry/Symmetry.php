<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

use Eznix86\PestStates\Option;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\Snapshot;
use LogicException;

final class Symmetry
{
    public const int MAX_PERMUTATIONS = 720;

    /**
     * @var array<string, int>
     */
    private array $indexes = [];

    /**
     * @var array<int, array<int, int>>
     */
    private array $products = [];

    /**
     * @param  list<Permutation>  $group
     */
    private function __construct(private readonly array $group)
    {
        foreach ($group as $index => $permutation) {
            $this->indexes[$permutation->signature()] = $index;
        }
    }

    public static function of(Spec $spec): self
    {
        if ($spec->alike !== [] && $spec->helpers !== []) {
            throw new LogicException('alike() does not work with shouldReceive() on the subject yet.');
        }

        foreach ($spec->alike as $values) {
            self::assertClosed($spec, $values);
        }

        return new self(self::permutations($spec->alike));
    }

    public function reduces(): bool
    {
        return count($this->group) > 1;
    }

    /**
     * @return list<Permutation>
     */
    public function group(): array
    {
        return $this->group;
    }

    public function canonical(State $state): string
    {
        $best = null;

        foreach (array_keys($this->group) as $index) {
            $image = $this->image($index, $state);

            if ($best === null || strcmp($image, $best) < 0) {
                $best = $image;
            }
        }

        return md5($best.$state->extra);
    }

    public function mapping(State $from, State $to): Permutation
    {
        $index = array_find_key($this->group, fn (Permutation $permutation, int $index): bool => $this->equal($index, $from, $to));

        return $this->group[$index ?? throw new LogicException('Two states with the same canonical form are not mirrors of each other.')];
    }

    /**
     * @return list<Permutation>
     */
    public function stabilizer(State $state): array
    {
        return array_values(array_filter(
            array_slice($this->group, 1, null, true),
            fn (Permutation $permutation): bool => $this->equal($this->indexes[$permutation->signature()], $state, $state),
        ));
    }

    public function mover(State $state): ?Permutation
    {
        return array_find(array_slice($this->group, 1), fn (Permutation $permutation): bool => ! $this->equal($this->indexes[$permutation->signature()], $state, $state));
    }

    /**
     * @return list<string>
     */
    public function differences(Permutation $permutation, State $state): array
    {
        $snapshot = new Snapshot;
        $after = self::fields($permutation->image($state->form));
        $lines = [];

        foreach (self::fields($state->form) as $name => $value) {
            if (serialize($value) !== serialize($after[$name] ?? null)) {
                $lines[] = sprintf('%s: %s becomes %s', $name, $snapshot->short($value), $snapshot->short($after[$name] ?? null));
            }
        }

        return $lines;
    }

    public function mirrored(Permutation $permutation, State $of, State $state): bool
    {
        return $of->extra === $state->extra && $this->equal($this->indexes[$permutation->signature()], $of, $state);
    }

    /**
     * @param  list<Option>  $options
     */
    public function position(Permutation $permutation, array $options, int $chosen): ?int
    {
        $wanted = $this->arguments($permutation, $options[$chosen]->arguments);

        return array_find_key($options, fn (Option $option): bool => $option->method === $options[$chosen]->method && $option->arguments === $wanted);
    }

    /**
     * @param  list<mixed>  $arguments
     * @return list<mixed>
     */
    public function arguments(Permutation $permutation, array $arguments): array
    {
        return array_map($permutation->image(...), $arguments);
    }

    /**
     * @param  list<mixed>  $values
     */
    public static function listed(array $values): string
    {
        $snapshot = new Snapshot;
        $items = array_map($snapshot->short(...), $values);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }

    /**
     * @param  list<list<int|string>>  $groups
     * @return list<Permutation>
     */
    private static function permutations(array $groups): array
    {
        $all = [[]];

        foreach ($groups as $values) {
            $next = [];

            foreach ($all as $pairs) {
                foreach (self::orderings($values) as $ordering) {
                    $next[] = [...$pairs, ...array_map(fn (int|string $from, int|string $to): array => [$from, $to], $values, $ordering)];
                }
            }

            $all = $next;

            if (count($all) > self::MAX_PERMUTATIONS) {
                throw new LogicException(sprintf('alike() supports at most %d permutations, for example one list of 6 values.', self::MAX_PERMUTATIONS));
            }
        }

        $permutations = array_map(fn (array $pairs): Permutation => new Permutation($pairs), $all);
        usort($permutations, fn (Permutation $a, Permutation $b): int => $a->weight() <=> $b->weight());

        return $permutations;
    }

    /**
     * @param  list<int|string>  $values
     * @return list<list<int|string>>
     */
    private static function orderings(array $values): array
    {
        if (count($values) <= 1) {
            return [$values];
        }

        $orderings = [];

        foreach ($values as $index => $first) {
            $rest = $values;
            unset($rest[$index]);

            foreach (self::orderings(array_values($rest)) as $ordering) {
                $orderings[] = [$first, ...$ordering];
            }
        }

        return $orderings;
    }

    /**
     * @param  list<int|string>  $values
     */
    private static function assertClosed(Spec $spec, array $values): void
    {
        foreach ($spec->calls as $call) {
            foreach ($call->argumentOptions as $options) {
                $inside = count(array_filter($values, fn (int|string $value): bool => in_array($value, $options, true)));

                if ($inside !== 0 && $inside !== count($values)) {
                    throw new LogicException(sprintf("alike() on %s needs every list that holds one of its values to hold all of them, but canReceive('%s') has only some.", self::listed($values), $call->method));
                }
            }
        }
    }

    private function image(int $index, State $state): string
    {
        return serialize([$this->group[$index]->image($state->form), $this->triggers($index, $state->triggers)]);
    }

    private function equal(int $index, State $of, State $to): bool
    {
        return $this->image($index, $of) === $this->image(0, $to);
    }

    /**
     * @param  array<int, array<int, bool>>  $triggers
     * @return array<int, array<int, bool>>
     */
    private function triggers(int $index, array $triggers): array
    {
        if ($triggers === []) {
            return [];
        }

        $image = [];

        foreach (array_keys($this->group) as $other) {
            $image[$other] = $triggers[$this->product($index, $other)];
        }

        return $image;
    }

    private function product(int $first, int $second): int
    {
        return $this->products[$first][$second] ??= $this->indexes[$this->group[$first]->then($this->group[$second])->signature()];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $form): array
    {
        $fields = [];

        foreach (is_array($form) ? $form : [] as $name => $value) {
            if ($name === 'subject' && is_array($value)) {
                foreach ($value as $field => $item) {
                    $fields[(string) $field] = $item;
                }
            } else {
                $fields[(string) $name] = $value;
            }
        }

        return $fields;
    }
}
