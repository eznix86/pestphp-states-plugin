<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use RuntimeException;

final class StateSpaceTooLarge extends RuntimeException
{
    public static function byStates(int $states, int $depth, int $maxStates): self
    {
        return new self(sprintf(
            'The state space is too large: %d states explored at depth %d, over the limit of maxStates(%d). Lower maxSteps(), or give fewer values to with(), mayReturn() and atTimes().',
            $states,
            $depth,
            $maxStates,
        ));
    }

    public static function byMemory(int $states, int $depth, int $used, int $limit): self
    {
        return new self(sprintf(
            'The state space is too large: %d states explored at depth %d, and PHP uses %dM of its %dM memory limit. Lower maxSteps(), or give fewer values to with(), mayReturn() and atTimes().',
            $states,
            $depth,
            intdiv($used, 1048576),
            intdiv($limit, 1048576),
        ));
    }
}
