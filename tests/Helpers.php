<?php

declare(strict_types=1);

use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Support\Entry;
use Eznix86\PestStates\UnfinishedChains;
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

function unfinishedChain(Closure $chain): ?string
{
    $chain();

    return UnfinishedChains::take()?->getMessage();
}

function lastExploration(): Entry
{
    $entries = Stats::all();

    return $entries[array_key_last($entries)] ?? throw new LogicException('No exploration has run yet.');
}
