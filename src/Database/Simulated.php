<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

trait Simulated
{
    public function supportsSavepoints(): bool
    {
        return false;
    }
}
