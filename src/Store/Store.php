<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\Spec;

interface Store
{
    public function start(Spec $spec, Run $run): void;

    public function call(Step $step): void;

    public function subject(): object;

    public function current(): ?object;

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

    public function stop(): void;
}
