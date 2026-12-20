<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Support;

use Mockery\Container;
use Mockery\Generator\CachingGenerator;
use Mockery\Generator\StringManipulationGenerator;

final class Mocks
{
    private static ?CachingGenerator $generator = null;

    public static function container(): Container
    {
        self::$generator ??= new CachingGenerator(StringManipulationGenerator::withDefaultPasses());

        return new Container(self::$generator);
    }
}
