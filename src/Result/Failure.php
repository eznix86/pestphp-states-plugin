<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

use Eznix86\PestStates\Spec\Rule;
use Throwable;

final readonly class Failure
{
    /**
     * @param  list<Step>  $steps
     * @param  list<array{method: string, arguments: list<mixed>}>  $stalledCalls
     * @param  array<string, int>  $exactCalls
     * @param  list<string>  $notes
     * @param  list<string>  $refused
     */
    public function __construct(
        public FailureKind $kind,
        public array $steps,
        public ?Rule $rule = null,
        public ?Throwable $exception = null,
        public array $stalledCalls = [],
        public ?string $file = null,
        public ?int $line = null,
        public array $exactCalls = [],
        public ?int $maxSteps = null,
        public array $notes = [],
        public ?int $loop = null,
        public ?string $advice = null,
        public array $refused = [],
    ) {}
}
