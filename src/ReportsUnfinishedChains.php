<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * @internal
 */
trait ReportsUnfinishedChains // @phpstan-ignore trait.unused
{
    #[Before]
    public function forgetUnfinishedChains(): void
    {
        UnfinishedChains::take();
    }

    #[After]
    public function failOnUnfinishedChain(): void
    {
        $error = UnfinishedChains::take();

        if ($error instanceof LogicException) {
            throw $error;
        }
    }
}
