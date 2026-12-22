<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

enum RuleKind: string
{
    case Never = 'toNever';
    case EndUp = 'toEndUp';
    case Stall = 'toNeverStall';
    case EveryStep = 'onEveryStep';
    case Eventually = 'toEventually';
    case AlwaysEventually = 'toAlwaysEventually';
    case EventuallyAlways = 'toEventuallyAlways';

    public function isLiveness(): bool
    {
        return in_array($this, [self::Eventually, self::AlwaysEventually, self::EventuallyAlways], true);
    }
}
