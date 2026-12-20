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
     * @var WeakMap<TestCase, array{base: string, states: int, steps: int, seconds: float}>|null
     */
    private static ?WeakMap $totals = null;

    public static function add(int $states, int $steps, float $seconds): void
    {
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase || ! (new ReflectionClass($test))->hasProperty(self::PROPERTY)) {
            return;
        }

        $property = new ReflectionProperty($test, self::PROPERTY);
        self::$totals ??= new WeakMap;

        $current = $property->getValue();
        $total = self::$totals[$test] ?? ['base' => is_string($current) ? $current : '', 'states' => 0, 'steps' => 0, 'seconds' => 0.0];
        $total = ['base' => $total['base'], 'states' => $total['states'] + $states, 'steps' => max($total['steps'], $steps), 'seconds' => $total['seconds'] + $seconds];
        self::$totals[$test] = $total;

        $property->setValue(null, $total['base'].'  '.Stats::line($total['states'], $total['steps'], $total['seconds']));
    }
}
