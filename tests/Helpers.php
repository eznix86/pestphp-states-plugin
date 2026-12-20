<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

function explorationFailure(Closure $exploration): string
{
    try {
        $exploration();
    } catch (ExpectationFailedException $e) {
        return $e->getMessage();
    }

    return '';
}
