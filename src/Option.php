<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Liveness\Action;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Spec;
use LogicException;

final readonly class Option
{
    /**
     * @param  list<mixed>  $arguments
     * @param  array{class: string, position: int, label: string}|null  $job
     * @param  list<array{method: string, arguments: list<mixed>}>  $racers
     */
    private function __construct(
        public int $id,
        public int $call,
        public string $method,
        public array $arguments,
        public ?int $limit,
        public int $times,
        public ?array $job,
        public array $racers = [],
    ) {}

    /**
     * @return list<self>
     */
    public static function allOf(Spec $spec): array
    {
        $options = [];

        foreach ($spec->calls as $call => $callSpec) {
            $partner = $callSpec->with === null ? null : self::partner($spec, $callSpec);

            foreach ($callSpec->combinations() as $arguments) {
                if (! $partner instanceof CallSpec) {
                    $options[] = new self(count($options), $call, $callSpec->method, $arguments, $callSpec->limit, $callSpec->concurrent, null);

                    continue;
                }

                foreach ($partner->combinations() as $other) {
                    $racers = [['method' => $callSpec->method, 'arguments' => $arguments], ['method' => $partner->method, 'arguments' => $other]];
                    $options[] = new self(count($options), $call, $callSpec->method, $arguments, $callSpec->limit, 2, null, $racers);
                }
            }
        }

        return $options;
    }

    private static function partner(Spec $spec, CallSpec $call): CallSpec
    {
        $partner = array_find($spec->calls, fn (CallSpec $other): bool => $other->method === $call->with);

        if (! $partner instanceof CallSpec) {
            throw new LogicException(sprintf('concurrently(with: \'%s\') needs canReceive(\'%s\') in the same chain.', $call->with, $call->with));
        }

        if ($partner === $call) {
            throw new LogicException(sprintf('concurrently(with: \'%s\') names its own call: use concurrently(2).', $call->with));
        }

        if ($partner->with !== null || $partner->concurrent > 1) {
            throw new LogicException(sprintf('concurrently(with: \'%s\') needs a plain canReceive(\'%s\'), without concurrently().', $call->with, $call->with));
        }

        return $partner;
    }

    /**
     * @param  array{class: string, position: int, label: string}  $job
     */
    public static function job(array $job): self
    {
        return new self(-1, -1, 'job', [], null, 1, $job);
    }

    public function limitReached(int $taken): bool
    {
        return $this->limit !== null && $taken >= $this->limit;
    }

    public function step(): Step
    {
        if ($this->job !== null) {
            return new Step('job', [], job: $this->job['class'], label: $this->job['label'], position: $this->job['position']);
        }

        return new Step($this->method, $this->arguments, times: $this->times, racers: $this->racers);
    }

    /**
     * @return array{method: string, arguments: list<mixed>}
     */
    public function described(): array
    {
        if ($this->job !== null) {
            return ['method' => 'job', 'arguments' => [$this->job['class'], $this->job['position'], $this->job['label']]];
        }

        return ['method' => $this->method, 'arguments' => $this->arguments];
    }

    public function action(): Action
    {
        if ($this->job !== null) {
            return new Action('runJob:'.$this->job['class'].':'.$this->job['position'], 'runJob', $this->job['label']);
        }

        return new Action($this->method.'#'.$this->id, $this->method, $this->label());
    }

    public function label(): string
    {
        $racers = $this->racers === [] ? [['method' => $this->method, 'arguments' => $this->arguments]] : $this->racers;

        return implode(' + ', array_map(fn (array $racer): string => Trace::call($racer['method'], $racer['arguments']), $racers));
    }
}
