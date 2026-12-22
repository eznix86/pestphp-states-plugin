<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

enum FailureKind
{
    case RuleBroken;
    case StepBroken;
    case EndUpMissed;
    case Stalled;
    case Unexpected;
    case BugNotFound;
    case Refused;
    case Deadlocked;
    case CountsUnreachable;
    case Uncovered;
    case LivenessBroken;
    case Undecided;
}
