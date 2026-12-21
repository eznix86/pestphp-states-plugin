<?php

declare(strict_types=1);

namespace Eznix86\PestStates {
    use Pest\Plugin;

    Expectations::register();
    Plugin::uses(ReportsUnfinishedChains::class);
}

namespace {
    use Eznix86\PestStates\Configuration;
    use Eznix86\PestStates\Replay;

    if (! function_exists('replay')) {
        function replay(mixed $subject): Replay
        {
            return new Replay($subject);
        }
    }

    if (! function_exists('states')) {
        function states(): Configuration
        {
            return new Configuration;
        }
    }
}
