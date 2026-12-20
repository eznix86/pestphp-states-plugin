<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

enum Status
{
    case Boundary;
    case PathEnd;
    case Unmet;
    case Refused;
    case Pruned;
    case Failed;
}
