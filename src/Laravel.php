<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Illuminate\Foundation\Application;
use Pest\TestSuite;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class Laravel
{
    public static function active(): bool
    {
        return self::resolve() instanceof Application;
    }

    public static function app(): Application
    {
        return self::resolve() ?? throw new \LogicException('This exploration needs a booted Laravel app. Run it in a test that extends the Testbench or Laravel TestCase.');
    }

    private static function resolve(): ?Application
    {
        $test = TestSuite::getInstance()->test;

        if (! class_exists(Application::class) || ! $test instanceof TestCase || ! property_exists($test, 'app')) {
            return null;
        }

        $app = (new ReflectionProperty($test, 'app'))->getValue($test);

        return $app instanceof Application ? $app : null;
    }
}
