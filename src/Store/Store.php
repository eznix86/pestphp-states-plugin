<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\State;

interface Store
{
    public function start(Spec $spec, Run $run): void;

    /**
     * @param  (Closure(): void)|null  $atCommit
     */
    public function call(Step $step, ?Closure $atCommit = null): void;

    public function subject(): object;

    public function current(): ?object;

    public function state(): State;

    public function frozenState(): State;

    public function copy(): ?object;

    /**
     * @return list<array{class: string, position: int, label: string}>
     */
    public function jobs(): array;

    public function fingerprint(): string;

    /**
     * @return array<string, string>
     */
    public function snapshot(): array;

    /**
     * @return list<string>
     */
    public function unwatchedWrites(): array;

    /**
     * @return array{file: string, line: int}|null
     */
    public function lastWrite(): ?array;

    public function stop(): void;
}
