<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

enum RuleKind: string
{
    case Never = 'toNever';
    case EndUp = 'toEndUp';
    case Stall = 'toNeverStall';
}
