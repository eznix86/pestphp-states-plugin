<?php

declare(strict_types=1);

namespace Eznix86\PestStates {
    use Pest\Plugin;

    Expectations::register();
    Plugin::uses(ReportsUnfinishedChains::class);
}

namespace {
    use Eznix86\PestStates\Configuration;

    if (! function_exists('states')) {
        function states(): Configuration
        {
            return new Configuration;
        }
    }
}
