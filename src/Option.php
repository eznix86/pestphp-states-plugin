<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Liveness\Action;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\Spec;

final readonly class Option
{
    /**
     * @param  list<mixed>  $arguments
     * @param  array{class: string, position: int, label: string}|null  $job
     */
    private function __construct(
        public int $id,
        public int $call,
        public string $method,
        public array $arguments,
        public ?int $limit,
        public int $times,
        public ?array $job,
    ) {}

    /**
     * @return list<self>
     */
    public static function allOf(Spec $spec): array
    {
        $options = [];

        foreach ($spec->calls as $call => $callSpec) {
            foreach ($callSpec->combinations() as $arguments) {
                $options[] = new self(count($options), $call, $callSpec->method, $arguments, $callSpec->limit, $callSpec->concurrent, null);
            }
        }

        return $options;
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

        return new Step($this->method, $this->arguments, times: $this->times);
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
        return Trace::call($this->method, $this->arguments);
    }
}
