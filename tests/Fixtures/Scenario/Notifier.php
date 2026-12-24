<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario;

interface Notifier
{
    public function send(): void;

    public function cancel(): void;
}
