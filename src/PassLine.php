<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Pest\TestSuite;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use WeakMap;

final class PassLine
{
    private const string PROPERTY = '__latestDescription';

    /**
     * @var WeakMap<TestCase, array{base: string, states: int, steps: int, seconds: float, complete: bool, seed: int|null}>|null
     */
    private static ?WeakMap $totals = null;

    public static function add(int $states, int $steps, float $seconds, bool $complete, ?int $seed = null): void
    {
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase || ! (new ReflectionClass($test))->hasProperty(self::PROPERTY)) {
            return;
        }

        $property = new ReflectionProperty($test, self::PROPERTY);
        self::$totals ??= new WeakMap;

        $current = $property->getValue();
        $total = self::$totals[$test] ?? ['base' => is_string($current) ? $current : '', 'states' => 0, 'steps' => 0, 'seconds' => 0.0, 'complete' => true, 'seed' => null];
        $total = ['base' => $total['base'], 'states' => $total['states'] + $states, 'steps' => max($total['steps'], $steps), 'seconds' => $total['seconds'] + $seconds, 'complete' => $total['complete'] && $complete, 'seed' => $total['seed'] ?? $seed];
        self::$totals[$test] = $total;

        $property->setValue(null, $total['base'].'  '.Stats::line($total['states'], $total['steps'], $total['seconds'], $total['complete'], $total['seed']));
    }
}
