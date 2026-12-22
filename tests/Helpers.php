<?php

declare(strict_types=1);

use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Support\Entry;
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

function queryTrace(string $message): string
{
    return implode("\n", array_values(array_filter(array_map('trim', explode("\n", $message)), fn (string $line): bool => str_starts_with($line, '#'))));
}

function unfinishedChain(Closure $chain): ?string
{
    $chain();

    try {
        test()->failOnUnfinishedChain();
    } catch (LogicException $e) {
        return $e->getMessage();
    }

    return null;
}

function lastExploration(): Entry
{
    $entries = Stats::all();

    return $entries[array_key_last($entries)] ?? throw new LogicException('No exploration has run yet.');
}
